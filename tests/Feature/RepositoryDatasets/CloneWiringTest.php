<?php

use App\Enums\DeploymentStatus;
use App\Enums\GitHubVisibility;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Exceptions\DatasetCommandFailed;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Datasets\DatasetClones;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewManifestResolver;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

require_once __DIR__ . '/../../Support/DatasetCloneHelpers.php';

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/app']);
    $this->triesAtProbe = null;
});

function dataCloneThread(ThreadSandboxState $state = ThreadSandboxState::Stopped): Thread
{
    return Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'box', 'sandbox_state' => $state, 'runner_state' => RunnerState::None, 'branch' => 'yak/thread-branch']);
}

/** A stopped thread that holds a copy of `v1`, and the Incus that has its disk. */
function dataCloneStoppedThread(Repository $repository): array
{
    $thread = dataCloneThread();
    $incus = simulateIncus();
    app(DatasetClones::class)->attach($thread, $repository, 'box');
    $incus->commands = [];

    return [$thread, $incus];
}

function dataClonePreview(Repository $repository, DeploymentStatus $status): BranchDeployment
{
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $resolver->shouldReceive('manifestFor')->andReturn([]);
    app()->instance(PreviewManifestResolver::class, $resolver);
    Http::fake(['10.0.0.5*' => function () {
        test()->triesAtProbe ??= dataCloneRan('stat -c %U');

        return Http::response('ok');
    }]);

    return BranchDeployment::factory()->create(['repository_id' => $repository->id, 'container_name' => 'deploy-9', 'status' => $status]);
}

/** Incus for a preview start: `incus list` gives the address. `$settleFailures` first tries to claim the mount fail. */
function dataClonePreviewIncus(string $status = 'STOPPED', int $settleFailures = 0): void
{
    Process::fake(function ($process) use ($status, &$settleFailures) {
        $command = implode(' ', (array) $process->command);

        return match (true) {
            str_contains($command, 'stat -c %U') && $settleFailures-- > 0 => Process::result(errorOutput: 'Error: Instance is not running', exitCode: 1),
            str_starts_with($command, 'incus info') => Process::result("Status: {$status}\n"),
            str_starts_with($command, 'incus list') => Process::result('deploy-9,10.0.0.5 (eth0)'),
            default => Process::result(),
        };
    });
}

function dataCloneRan(string $needle): int
{
    return count(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, $needle)));
}

it('clones the dataset into a restored thread sandbox and takes it away when the sandbox is destroyed', function () {
    dataCloneDataset($this->repository);
    $incus = simulateIncus();
    $thread = dataCloneThread(ThreadSandboxState::Destroyed);
    $thread->update(['sandbox_deleted_unchecked_reason' => 'deleted']);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and($incus->disk)->toBe("yak-clone-thread-{$thread->id}")
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull()
        ->and(DatasetClone::sole()->settled_at)->not->toBeNull();

    app(ThreadSandbox::class)->destroy($thread->fresh(), preserveWork: false);

    expect($incus->volumes)->toBe([])
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull();
});

it('still restores a sandbox when the clone fails', function () {
    dataCloneDataset($this->repository);
    $incus = simulateIncus();
    $incus->failFrom = 1;
    $thread = dataCloneThread(ThreadSandboxState::Destroyed);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(DatasetClone::count())->toBe(0)
        ->and($thread->restoreSteps()->where('status', RestoreStepStatus::Failed)->count())->toBe(0);
});

it('wakes a stopped thread with the current data, attached and then settled around the start', function () {
    $dataset = dataCloneDataset($this->repository);
    [$thread, $incus] = dataCloneStoppedThread($this->repository);
    $version = dataClonePublish($dataset);
    $thread->update(['sandbox_deleted_unchecked_reason' => 'deleted']);
    Cache::put("thread-sandbox:data-stuck:{$thread->id}", now()->subDays(3)->getTimestamp(), 3600);

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and(DatasetClone::sole()->dataset_version_id)->toBe($version->id)
        ->and(DatasetClone::sole()->settled_at)->not->toBeNull()
        ->and(array_column(app(SandboxManager::class)->calls, 'operation'))->toContain('start')
        ->and(Cache::has("thread-sandbox:data-stuck:{$thread->id}"))->toBeFalse()
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();
});

it('gives a restarted sandbox the current data too', function () {
    $dataset = dataCloneDataset($this->repository);
    [$thread] = dataCloneStoppedThread($this->repository);
    $thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    $version = dataClonePublish($dataset);

    expect(app(ThreadSandbox::class)->restart($thread))->toBeTrue()
        ->and(DatasetClone::sole()->dataset_version_id)->toBe($version->id);
});

it('keeps the copy of a running and of a paused sandbox', function (ThreadSandboxState $state) {
    $dataset = dataCloneDataset($this->repository);
    [$thread, $incus] = dataCloneStoppedThread($this->repository);
    $thread->update(['sandbox_state' => $state]);
    dataClonePublish($dataset);

    app(ThreadSandbox::class)->ensureAwake($thread);

    expect(app(ThreadSandbox::class)->releaseStaleData($thread))->toBeFalse()
        ->and(implode("\n", $incus->commands))->not->toContain('device')->not->toContain('volume');
})->with([ThreadSandboxState::Running, ThreadSandboxState::Paused]);

it('starts the sandbox when the data refresh fails', function () {
    $dataset = dataCloneDataset($this->repository);
    [$thread, $incus] = dataCloneStoppedThread($this->repository);
    dataClonePublish($dataset);
    $incus->failOn = ['volume', 'device'];

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('does not start a sandbox whose copy may not stay and cannot leave', function () {
    dataCloneDataset($this->repository, ['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    [$thread, $incus] = dataCloneStoppedThread($this->repository);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus->failOn = ['device remove'];

    expect(fn () => app(ThreadSandbox::class)->ensureAwake($thread))->toThrow(DatasetCommandFailed::class)
        ->and(array_column(app(SandboxManager::class)->calls, 'operation'))->not->toContain('start')
        ->and(DatasetClone::sole()->destroyed_at)->toBeNull();
});

it('takes the copy away when an unfinished start left the container of a limited thread running', function () {
    dataCloneDataset($this->repository);
    [$thread] = dataCloneStoppedThread($this->repository);
    Thread::whereKey($thread->id)->update(['has_public_repo_limits' => true]);
    $sandboxes = app(SandboxManager::class);
    $sandboxes->leaveRunning($thread);
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_starts_with(implode(' ', $process->command), 'incus info') ? Process::result('Status: ' . strtoupper($sandboxes->state($thread)->value) . "\n") : Process::result());

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and(dataCloneRan('device remove box data'))->toBe(1);
});

it('releases the old copy of a stopped thread only while it can take the sandbox lock', function () {
    $dataset = dataCloneDataset($this->repository);
    [$thread] = dataCloneStoppedThread($this->repository);
    dataClonePublish($dataset);
    $lock = Cache::lock("thread-sandbox:{$thread->id}", 60);
    $lock->get();

    expect(app(ThreadSandbox::class)->releaseStaleData($thread))->toBeFalse()
        ->and(DatasetClone::sole()->destroyed_at)->toBeNull();

    $lock->release();

    expect(app(ThreadSandbox::class)->releaseStaleData($thread))->toBeTrue()
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull();
});

it('takes a copy that may not stay off before a start that only saves work, and brings no newer data', function () {
    $dataset = dataCloneDataset($this->repository);
    [$thread, $incus] = dataCloneStoppedThread($this->repository);
    dataClonePublish($dataset);
    $dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);

    app(ThreadSandbox::class)->destroy($thread);

    expect($incus->disk)->toBeNull()
        ->and(implode("\n", $incus->commands))->not->toContain('volume copy')
        ->and(array_column(app(SandboxManager::class)->calls, 'operation'))->toContain('start');
});

it('holds the sandbox for a day when its copy cannot leave, then deletes it unchecked and says why', function (bool $isWithheld, bool $isRefused, string $status, string $reason) {
    dataCloneDataset($this->repository);
    [$thread, $incus] = dataCloneStoppedThread($this->repository);
    if ($isRefused) {
        DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    }
    if ($isWithheld) {
        Dataset::query()->update(['secret_names' => ['DATA_TOKEN']]);
        $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    }
    $incus->status = $status;
    $incus->failOnce = ['device remove'];
    $operations = fn (): array => array_column(app(SandboxManager::class)->calls, 'operation');

    app(ThreadSandbox::class)->destroy($thread);
    $this->travel(23)->hours();
    Cache::forget("thread-sandbox:preserve-backoff:{$thread->id}");
    $incus->failOnce = ['device remove'];
    app(ThreadSandbox::class)->destroy($thread->fresh());

    expect($operations())->not->toContain('destroy')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();

    $this->travel(2)->hours();
    // With an unknown state no detach is tried before the delete, so the one after the delete must work.
    $incus->failOnce = $status === 'ERROR' ? [] : ['device remove'];
    app(ThreadSandbox::class)->destroy($thread->fresh());

    expect($operations())->toContain('destroy')->not->toContain('start')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBe("The sandbox was deleted and could not be checked for unsaved work first, because a data copy that Yak may not keep could not be removed: {$reason}.")
        ->and($incus->volumes)->toBe([]);
})->with([
    'withheld' => [true, false, 'STOPPED', 'the repository is public and its data was downloaded with a login'],
    'refused path' => [false, true, 'STOPPED', 'its mount path is no longer allowed'],
    'both, withheld first' => [true, true, 'STOPPED', 'the repository is public and its data was downloaded with a login, and its mount path is no longer allowed'],
    'state unknown' => [true, false, 'ERROR', 'the repository is public and its data was downloaded with a login'],
]);

it('writes no notice when the destroy itself fails after that day', function () {
    dataCloneDataset($this->repository);
    [$thread, $incus] = dataCloneStoppedThread($this->repository);
    DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    Cache::put("thread-sandbox:data-stuck:{$thread->id}", now()->subHours(25)->getTimestamp(), 3600);
    $incus->failOn = ['device remove'];
    $failing = Mockery::mock(SandboxManager::class)->shouldIgnoreMissing();
    $failing->shouldReceive('reconcile')->andReturn(ThreadSandboxState::Stopped);
    $failing->shouldReceive('destroy')->andThrow(new RuntimeException('incus is down'));
    app()->instance(SandboxManager::class, $failing);

    expect(fn () => app(ThreadSandbox::class)->destroy($thread))->toThrow(RuntimeException::class, 'incus is down')
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();
});

it('attaches a copy to a new preview and deletes it after the container', function () {
    dataCloneDataset($this->repository);
    Process::fake();
    $preview = dataClonePreview($this->repository, DeploymentStatus::Starting);
    $manager = app(DeploymentContainerManager::class);

    $manager->createFromTemplate($preview);
    $manager->destroy($preview);

    $commands = ranProcessCommands();
    expect(dataCloneRan("source=yak-clone-preview-{$preview->id} path=/data/geo"))->toBe(1)
        ->and(array_search("incus storage volume delete tank yak-clone-preview-{$preview->id}", $commands, true))
        ->toBeGreaterThan(array_search('incus delete --force deploy-9', $commands, true))
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull();
});

it('wakes a sleeping preview with the current data, before the container starts', function () {
    $dataset = dataCloneDataset($this->repository);
    $preview = dataClonePreview($this->repository, DeploymentStatus::Starting);
    dataClonePreviewIncus();
    app(DatasetClones::class)->attach($preview, $this->repository, 'deploy-9');
    $version = dataClonePublish($dataset);

    app(DeploymentContainerManager::class)->start($preview);

    $commands = ranProcessCommands();
    $swap = array_search("incus config device add deploy-9 data disk pool=tank source=yak-clone-preview-{$preview->id}-next path=/data/geo", $commands, true);
    expect(DatasetClone::sole()->dataset_version_id)->toBe($version->id)
        ->and($swap)->not->toBeFalse()
        ->and(array_search('incus start deploy-9', $commands, true))->toBeGreaterThan($swap);
});

it('settles a preview after the start, and once more after the health probe when that failed', function (int $failures, int $tries, bool $isSettled) {
    dataCloneDataset($this->repository);
    $preview = dataClonePreview($this->repository, DeploymentStatus::Starting);
    dataClonePreviewIncus(settleFailures: $failures);
    app(DatasetClones::class)->attach($preview, $this->repository, 'deploy-9');

    app(DeploymentContainerManager::class)->start($preview);

    expect($this->triesAtProbe)->toBe(1)
        ->and(dataCloneRan('stat -c %U'))->toBe($tries)
        ->and(DatasetClone::sole()->settled_at !== null)->toBe($isSettled);
})->with([[0, 1, true], [1, 2, true], [2, 2, false]]);

it('changes no disk of a preview whose container lock is taken', function () {
    $dataset = dataCloneDataset($this->repository);
    $preview = dataClonePreview($this->repository, DeploymentStatus::Hibernated);
    dataClonePreviewIncus('RUNNING');
    app(DatasetClones::class)->attach($preview, $this->repository, 'deploy-9');
    dataClonePublish($dataset);
    Cache::lock("deployment-container:{$preview->id}", 600)->get();
    $manager = app(DeploymentContainerManager::class);

    expect($manager->releaseStaleData($preview))->toBeFalse();
    // The container runs already, so the start goes on without the lock.
    $manager->start($preview);

    expect(dataCloneRan('incus start'))->toBe(0)
        ->and(dataCloneRan('device'))->toBe(1)
        ->and(DatasetClone::sole()->destroyed_at)->toBeNull();
});

it('waits for the container lock within its budget and then fails with a sentence', function () {
    config(['yak.deployments.container_lock_wait_seconds' => 15, 'yak.deployments.container_lock_budget_seconds' => 120]);
    $preview = dataClonePreview($this->repository, DeploymentStatus::Starting);
    dataClonePreviewIncus();
    Cache::lock("deployment-container:{$preview->id}", 600)->get();
    $startedAt = now();

    expect(fn () => app(DeploymentContainerManager::class)->start($preview))->toThrow(RuntimeException::class, 'within 120 seconds')
        ->and(dataCloneRan('incus start'))->toBe(0)
        ->and(dataCloneRan('incus info'))->toBeGreaterThan(2)
        ->and($startedAt->diffInSeconds(now()))->toBeLessThanOrEqual(120);
});
