<?php

use App\Enums\DatasetVersionStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Datasets\DatasetSweep;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

require_once __DIR__ . '/../../Support/DatasetCloneHelpers.php';

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $this->repository = Repository::factory()->create(['slug' => 'demo']);
    $this->dataset = dataCloneDataset($this->repository);
    $this->old = $this->dataset->currentVersion()->first();
});

/** Incus with these volumes, all old enough to be left over. */
function dataCloneSweepIncus(array $volumes = [], string $status = 'STOPPED'): stdClass
{
    $incus = simulateIncus($volumes, status: $status);
    $incus->volumes = array_fill_keys($volumes, now()->subHours(2)->toIso8601ZuluString());

    return $incus;
}

/** A copy of the current version whose thread is stopped. */
function dataCloneSweepThread(string $container, ThreadSandboxState $state = ThreadSandboxState::Stopped): Thread
{
    $thread = Thread::factory()->create(['repo' => 'demo', 'sandbox_container' => $container, 'sandbox_state' => $state, 'runner_state' => RunnerState::None]);
    dataCloneSweepRow($thread, $container);

    return $thread;
}

function dataCloneSweepRow(Thread|BranchDeployment $owner, string $container): DatasetClone
{
    return DatasetClone::factory()->create(['dataset_version_id' => Dataset::sole()->current_version_id, 'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'volume_name' => DatasetClone::volumeNameFor($owner), 'container_name' => $container]);
}

function dataCloneReleased(Thread|BranchDeployment $owner): bool
{
    return DatasetClone::where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())->sole()->destroyed_at !== null;
}

it('releases old copies of stopped threads and sleeping previews only, and keeps a snapshot that is still used', function () {
    $stopped = dataCloneSweepThread('stopped');
    $busy = dataCloneSweepThread('busy');
    $running = dataCloneSweepThread('running', ThreadSandboxState::Running);
    $sleeping = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'status' => DeploymentStatus::Hibernated]);
    $awake = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'status' => DeploymentStatus::Running]);
    dataCloneSweepRow($sleeping, 'sleeping');
    dataCloneSweepRow($awake, 'awake');
    dataClonePublish($this->dataset);
    dataCloneSweepIncus();
    Cache::lock("thread-sandbox:{$busy->id}", 60)->get();

    expect(app(DatasetSweep::class)->run())->toBe(2)
        ->and(array_map(dataCloneReleased(...), [$stopped, $sleeping, $busy, $running, $awake]))->toBe([true, true, false, false, false])
        ->and($this->old->fresh()->status)->toBe(DatasetVersionStatus::Ready);
});

it('releases a copy whose container is gone, retires the old snapshot, and finds nothing the next time', function () {
    $thread = dataCloneSweepThread('gone');
    dataClonePublish($this->dataset);
    $unused = dataClonePublish($this->dataset, 'v3');
    dataClonePublish($this->dataset, 'v4');
    Process::fake(fn ($process) => in_array('info', $process->command, true)
        ? Process::result(errorOutput: 'Error: Failed to fetch instance "gone" in project "default": Instance not found', exitCode: 1)
        : Process::result());

    $this->artisan('yak:dataset-sweep')->expectsOutputToContain('Reclaimed 3 dataset item(s).')->assertExitCode(0);

    expect(dataCloneReleased($thread))->toBeTrue()
        ->and($this->old->fresh()->status)->toBe(DatasetVersionStatus::Retired)
        ->and($unused->fresh()->status)->toBe(DatasetVersionStatus::Retired);

    $this->artisan('yak:dataset-sweep')->expectsOutputToContain('Reclaimed 0 dataset item(s).')->assertExitCode(0);
});

it('treats a container as gone only on a not found answer, with or without an owner', function (string $error, bool $isReleased, bool $hasOwner) {
    $thread = dataCloneSweepThread('box');
    if (! $hasOwner) {
        Thread::withoutGlobalScopes()->whereKey($thread->id)->delete();
    }
    Process::fake(fn ($process) => in_array('info', $process->command, true) ? Process::result(errorOutput: $error, exitCode: 1) : Process::result());

    app(DatasetSweep::class)->run();

    expect(DatasetClone::sole()->destroyed_at !== null)->toBe($isReleased)
        ->and(str_contains(implode("\n", ranProcessCommands()), 'device remove'))->toBe($isReleased);
})->with([
    'not found' => ['Error: Failed to fetch instance "box" in project "default": Instance not found', true],
    'timeout' => ['The command timed out.', false],
    'no message' => ['', false],
    'no connection' => ['Error: connection refused', false],
])->with(['owner' => true, 'no owner' => false]);

it('keeps and reports a copy whose owner is gone while its container lives', function (string $status) {
    $thread = dataCloneSweepThread('box');
    Thread::withoutGlobalScopes()->whereKey($thread->id)->delete();
    dataCloneSweepIncus(status: $status);
    Log::spy();

    expect(app(DatasetSweep::class)->run())->toBe(0)
        ->and(DatasetClone::sole()->destroyed_at)->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'owner is gone') && $context['volume'] === "yak-clone-thread-{$thread->id}");
})->with(['RUNNING', 'STOPPED']);

it('goes on with the other copies when one cannot be released', function () {
    DatasetClone::factory()->create(['dataset_version_id' => $this->old->id, 'volume_name' => 'yak-clone-thread-9001', 'container_name' => 'gone']);
    $thread = dataCloneSweepThread('box');
    dataClonePublish($this->dataset);
    Process::fake(fn ($process) => match (true) {
        in_array('gone', $process->command, true) && in_array('info', $process->command, true) => Process::result(errorOutput: 'Error: Failed to fetch instance "gone": Instance not found', exitCode: 1),
        str_contains(implode(' ', $process->command), 'yak-clone-thread-9001') => Process::result(errorOutput: 'busy', exitCode: 1),
        in_array('info', $process->command, true) => Process::result("Status: STOPPED\n"),
        default => Process::result(),
    });

    app(DatasetSweep::class)->run();

    expect(dataCloneReleased($thread))->toBeTrue()
        ->and(DatasetClone::where('volume_name', 'yak-clone-thread-9001')->sole()->destroyed_at)->toBeNull();
});

it('deletes only left-over clone volumes that are over an hour old, named by no live row and not in use', function () {
    $live = 'yak-clone-thread-' . dataCloneSweepThread('box')->id;
    $incus = dataCloneSweepIncus([$live, 'yak-clone-thread-501', 'yak-clone-thread-502-next', 'yak-clone-preview-503', 'yak-clone-thread-504', 'yak-clone-thread-505x', 'yak-clone-thread-506']);
    $incus->volumes['yak-clone-thread-504'] = now()->subMinutes(59)->toIso8601ZuluString();
    $incus->disk = 'yak-clone-thread-506';

    expect(app(DatasetSweep::class)->run())->toBe(3)
        ->and(array_keys($incus->volumes))->toBe([$live, 'yak-clone-thread-504', 'yak-clone-thread-505x', 'yak-clone-thread-506']);
});

it('never deletes a main data volume, and reports once a day an old one that no dataset names', function () {
    $this->dataset->update(['volume_name' => 'yak-data-5-demo']);
    $incus = dataCloneSweepIncus(['yak-data-5-demo', 'yak-data-77-gone', 'yak-data-78-new', 'yak-data-notmine']);
    $incus->volumes['yak-data-78-new'] = now()->subMinutes(59)->toIso8601ZuluString();
    Log::spy();

    app(DatasetSweep::class)->run();
    app(DatasetSweep::class)->run();

    expect($incus->volumes)->toHaveCount(4);
    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'no dataset names it') && $context === ['volume' => 'yak-data-77-gone']);

    $this->travel(25)->hours();
    app(DatasetSweep::class)->run();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['volume' => 'yak-data-77-gone'])->twice();
});

it('deletes no left-over volume when the volume list cannot be read', function () {
    $incus = dataCloneSweepIncus(['yak-clone-thread-501']);
    $incus->listFails = true;

    app(DatasetSweep::class)->run();

    expect($incus->volumes)->toHaveKey('yak-clone-thread-501');
});

it('runs every hour without overlapping itself', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'yak:dataset-sweep'));

    expect([$event->expression, $event->withoutOverlapping, $event->expiresAt])->toBe(['0 * * * *', true, 120]);
});
