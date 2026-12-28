<?php

use App\Enums\DatasetVersionStatus;
use App\Enums\DeploymentStatus;
use App\Enums\GitHubVisibility;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Exceptions\DatasetCommandFailed;
use App\Exceptions\SandboxCommandFailed;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Datasets\DatasetClones;
use App\Services\Datasets\DatasetSweep;
use App\Services\Datasets\DatasetUpdates;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewManifestResolver;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Tests\Support\LocalGitSandboxManager;

beforeEach(function () {
    Sleep::fake();
    config(['yak.sandbox.incus_pool' => 'tank']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/app']);
});

function withReadyDataset(Repository $repository): Dataset
{
    $dataset = Dataset::factory()->create(['repository_id' => $repository->id, 'volume_name' => 'yak-data-acme-app', 'mount_path' => '/data/geo']);
    $version = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v1', 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $version->id]);

    return $dataset;
}

function datasetCommandCount(string $needle): int
{
    return count(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, $needle)));
}

function destroyedRestorableThread(): Thread
{
    return Thread::factory()->create([
        'repo' => 'acme/app',
        'branch' => 'yak/thread-branch',
        'sandbox_state' => ThreadSandboxState::Destroyed,
        'runner_state' => RunnerState::None,
    ]);
}

it('clones the dataset into a restored thread sandbox', function () {
    withReadyDataset($this->repository);
    Process::fake();
    $thread = destroyedRestorableThread();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue();

    expect(datasetCommandCount("storage volume copy tank/yak-data-acme-app/v1 tank/yak-clone-thread-{$thread->id}"))->toBe(1)
        ->and(datasetCommandCount("source=yak-clone-thread-{$thread->id} path=/data/geo"))->toBe(1)
        ->and(DatasetClone::count())->toBe(1);
});

it('runs no incus volume command for an undeclared repository', function () {
    Process::fake();

    expect(app(SandboxRestorer::class)->restore(destroyedRestorableThread()))->toBeTrue();

    Process::assertNothingRan();
});

it('still restores when the clone fails', function () {
    withReadyDataset($this->repository);
    Process::fake(['*' => Process::result(errorOutput: 'pool full', exitCode: 1)]);
    $thread = destroyedRestorableThread();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(DatasetClone::count())->toBe(0)
        ->and($thread->restoreSteps()->get()->every(fn ($step) => $step->status !== RestoreStepStatus::Failed))->toBeTrue();
});

it('removes the clone when a thread sandbox is destroyed and revives it on restore', function () {
    $directory = sys_get_temp_dir() . '/yak-dataset-' . uniqid();
    mkdir($directory, 0777, true);
    $git = LocalGitSandboxManager::withRepository($directory);
    app()->instance(SandboxManager::class, $git);
    withReadyDataset($this->repository);
    Process::fake();
    $thread = Thread::factory()->create([
        'repo' => 'acme/app',
        'sandbox_container' => 'yak-thread-77',
        'sandbox_state' => ThreadSandboxState::Running,
        'runner_state' => RunnerState::None,
        'branch' => $git->branch,
    ]);
    $first = app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-77');

    app(ThreadSandbox::class)->destroy($thread);
    $thread->refresh();
    app(ThreadSandbox::class)->destroy($thread);

    expect($first->fresh()->destroyed_at)->not->toBeNull()
        ->and(datasetCommandCount("storage volume delete tank yak-clone-thread-{$thread->id}"))->toBe(2);

    app(SandboxRestorer::class)->restore($thread->fresh());

    expect(DatasetClone::count())->toBe(1)
        ->and($first->fresh()->destroyed_at)->toBeNull();

    File::deleteDirectory($directory);
});

it('attaches a clone to a preview and deletes it after the container', function () {
    withReadyDataset($this->repository);
    Process::fake();
    $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'container_name' => 'deploy-5']);
    $manager = app(DeploymentContainerManager::class);

    $manager->createFromTemplate($deployment);
    expect(datasetCommandCount("source=yak-clone-preview-{$deployment->id} path=/data/geo"))->toBe(1);

    $manager->destroy($deployment);
    $manager->destroy($deployment);

    $commands = ranProcessCommands();
    $containerDelete = array_search('incus delete --force deploy-5', $commands, true);
    $volumeDelete = array_search("incus storage volume delete tank yak-clone-preview-{$deployment->id}", $commands, true);

    expect($containerDelete)->not->toBeFalse()
        ->and($volumeDelete)->toBeGreaterThan($containerDelete)
        ->and(datasetCommandCount('storage volume delete'))->toBe(2);
});

it('recreates a preview clone on the same row', function () {
    withReadyDataset($this->repository);
    Process::fake();
    $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'container_name' => 'deploy-6']);
    $manager = app(DeploymentContainerManager::class);

    $manager->createFromTemplate($deployment);
    $manager->destroy($deployment);
    $manager->createFromTemplate($deployment);

    expect(DatasetClone::count())->toBe(1)
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();
});

function stoppedThreadWithCopy(Repository $repository, string $container = 'yak-thread-88'): Thread
{
    $thread = Thread::factory()->create([
        'repo' => $repository->slug,
        'sandbox_container' => $container,
        'sandbox_state' => ThreadSandboxState::Stopped,
        'runner_state' => RunnerState::None,
    ]);
    Process::fake();
    app(DatasetClones::class)->attach($thread, $repository, $container);

    return $thread;
}

function publishNewVersion(Dataset $dataset, string $name = 'v2'): DatasetVersion
{
    $version = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => $name, 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $version->id]);

    return $version;
}

function fakeStoppedIncus(string $status = 'STOPPED'): void
{
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_starts_with(implode(' ', $process->command), 'incus info') ? Process::result("Status: {$status}\n") : (str_contains(implode(' ', $process->command), 'volume show') ? Process::result(exitCode: 1) : Process::result()));
}

it('wakes a stopped thread with the current data, before the container starts', function () {
    $dataset = withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    $v2 = publishNewVersion($dataset);
    fakeStoppedIncus();

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->ready)->toBeTrue()
        ->and(DatasetClone::first()->dataset_version_id)->toBe($v2->id)
        ->and(datasetCommandCount('device add yak-thread-88 data disk'))->toBe(1)
        ->and(array_column(app(SandboxManager::class)->calls, 'operation'))->toContain('start')
        ->and(datasetCommandCount('stat -c %U'))->toBe(1);
});

it('wakes a thread that started without data with the data', function () {
    $dataset = withReadyDataset($this->repository);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'yak-thread-89', 'sandbox_state' => ThreadSandboxState::Stopped, 'runner_state' => RunnerState::None]);
    fakeStoppedIncus();

    app(ThreadSandbox::class)->ensureAwake($thread);

    expect(DatasetClone::count())->toBe(1)
        ->and(datasetCommandCount('device add yak-thread-89 data disk'))->toBe(1);
});

it('wakes a stopped thread with a current copy without any incus command', function () {
    withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    DatasetClone::query()->update(['settled_at' => now()]);
    Process::swap(new ProcessFactory);
    Process::fake();

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue();

    Process::assertNothingRan();
});

it('keeps the copy of a running and of a paused sandbox after a new snapshot, also over a pause and resume', function () {
    $dataset = withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    $thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    $v1 = DatasetClone::first()->dataset_version_id;
    publishNewVersion($dataset);
    Process::swap(new ProcessFactory);
    Process::fake();
    $sandbox = app(ThreadSandbox::class);

    $sandbox->ensureAwake($thread);
    app(SandboxManager::class)->pause($thread);
    $thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    $sandbox->ensureAwake($thread->fresh());

    Process::assertNothingRan();
    expect(DatasetClone::first()->dataset_version_id)->toBe($v1);
});

it('starts the sandbox when the data refresh fails', function () {
    $dataset = withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    publishNewVersion($dataset);
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_starts_with(implode(' ', $process->command), 'incus info') ? Process::result("Status: STOPPED\n") : Process::result(errorOutput: 'busy', exitCode: 1));

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('does not start a sandbox that holds a login copy of a repository that is public now, and tries again later', function () {
    $dataset = withReadyDataset($this->repository);
    $dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    $thread = stoppedThreadWithCopy($this->repository);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_starts_with(implode(' ', $process->command), 'incus info') ? Process::result("Status: STOPPED\n") : (str_contains(implode(' ', $process->command), 'device remove') ? Process::result(errorOutput: 'busy', exitCode: 1) : Process::result()));

    expect(fn () => app(ThreadSandbox::class)->ensureAwake($thread))->toThrow(DatasetCommandFailed::class);
    expect(array_column(app(SandboxManager::class)->calls, 'operation'))->not->toContain('start')
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();
});

/** The first `incus info` answers with each status in turn; the last one stays, until a stop that works makes it STOPPED. */
function sandboxBehindStoppedRow(array $statuses, bool $stopWorks = true): FakeSandboxManager
{
    $sandboxes = new class($statuses, $stopWorks) extends FakeSandboxManager
    {
        public ?bool $hadCopyAtStart = null;

        /** @param list<string> $statuses */
        public function __construct(public array $statuses, private bool $stopWorks) {}

        public function stop(Thread $thread, int $timeoutSeconds): void
        {
            if ($this->stopWorks) {
                $this->statuses = ['STOPPED'];
            }
        }

        public function start(Thread $thread): void
        {
            $this->hadCopyAtStart = DatasetClone::first()->destroyed_at === null;
            parent::start($thread);
        }
    };
    app()->instance(SandboxManager::class, $sandboxes);
    Process::swap(new ProcessFactory);
    Process::fake(function ($process) use ($sandboxes) {
        if (! str_starts_with(implode(' ', $process->command), 'incus info')) {
            return Process::result();
        }

        $status = count($sandboxes->statuses) > 1 ? array_shift($sandboxes->statuses) : $sandboxes->statuses[0];

        return $status === 'UNREADABLE' ? Process::result(errorOutput: 'Error: timed out', exitCode: 1) : Process::result("Status: {$status}\n");
    });

    return $sandboxes;
}

function stoppedThreadWithWithheldCopy(Repository $repository): Thread
{
    withReadyDataset($repository)->update(['secret_names' => ['DATA_TOKEN']]);
    $repository->update(['github_visibility' => GitHubVisibility::Private]);
    $thread = stoppedThreadWithCopy($repository);
    $repository->update(['github_visibility' => GitHubVisibility::Public]);

    return $thread;
}

it('stops a container that is up behind a stopped row and takes the withheld copy off before the start', function (array $statuses) {
    $thread = stoppedThreadWithWithheldCopy($this->repository);
    $sandboxes = sandboxBehindStoppedRow($statuses);

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($sandboxes->hadCopyAtStart)->toBeFalse()
        ->and(datasetCommandCount('device remove yak-thread-88 data'))->toBe(1);
})->with([
    'running' => [['RUNNING']],
    'frozen' => [['FROZEN']],
    'second status lookup fails' => [['RUNNING', 'UNREADABLE']],
]);

it('does not start a sandbox whose withheld copy is still there after the stop', function () {
    $thread = stoppedThreadWithWithheldCopy($this->repository);
    $sandboxes = sandboxBehindStoppedRow(['RUNNING'], stopWorks: false);

    expect(fn () => app(ThreadSandbox::class)->ensureAwake($thread))->toThrow(DatasetCommandFailed::class);
    expect($sandboxes->hadCopyAtStart)->toBeNull()
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('gives the data of a restart too, and records the sandbox as stopped when it must not start', function () {
    $dataset = withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    $thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    $v2 = publishNewVersion($dataset);
    fakeStoppedIncus();

    expect(app(ThreadSandbox::class)->restart($thread))->toBeTrue()
        ->and(DatasetClone::first()->dataset_version_id)->toBe($v2->id);
});

it('releases the old copy of a stopped thread under its lock, and skips a thread whose lock is taken', function () {
    $dataset = withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    $v1 = DatasetVersion::first();
    publishNewVersion($dataset);
    fakeStoppedIncus();
    $lock = Cache::lock("thread-sandbox:{$thread->id}", 60);
    $lock->get();

    expect(app(ThreadSandbox::class)->releaseStaleData($thread))->toBeFalse()
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();

    $lock->release();

    expect(app(ThreadSandbox::class)->releaseStaleData($thread))->toBeTrue()
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull()
        ->and($v1->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

it('releases nothing from a thread that is not stopped', function () {
    $dataset = withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    $thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    publishNewVersion($dataset);
    fakeStoppedIncus();

    expect(app(ThreadSandbox::class)->releaseStaleData($thread))->toBeFalse();

    Process::assertNothingRan();
});

it('sweeps old copies of stopped threads and sleeping previews, then deletes the old snapshot', function () {
    $dataset = withReadyDataset($this->repository);
    $v1 = DatasetVersion::first();
    $thread = stoppedThreadWithCopy($this->repository);
    $busy = stoppedThreadWithCopy($this->repository, 'yak-thread-90');
    $running = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'yak-thread-91', 'sandbox_state' => ThreadSandboxState::Running]);
    $sleeping = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'container_name' => 'deploy-7', 'status' => DeploymentStatus::Hibernated]);
    $awake = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'container_name' => 'deploy-8', 'status' => DeploymentStatus::Running]);
    Process::fake();
    app(DatasetClones::class)->attach($running, $this->repository, 'yak-thread-91');
    app(DatasetClones::class)->attach($sleeping, $this->repository, 'deploy-7');
    app(DatasetClones::class)->attach($awake, $this->repository, 'deploy-8');
    publishNewVersion($dataset);
    fakeStoppedIncus();
    Cache::lock("thread-sandbox:{$busy->id}", 60)->get();

    $reclaimed = app(DatasetSweep::class)->run();

    $released = DatasetClone::whereNotNull('destroyed_at')->pluck('owner_id', 'owner_type')->all();
    expect(DatasetClone::whereNotNull('destroyed_at')->count())->toBe(2)
        ->and(DatasetClone::where('owner_id', $thread->id)->where('owner_type', Thread::class)->first()->destroyed_at)->not->toBeNull()
        ->and(DatasetClone::where('owner_id', $sleeping->id)->where('owner_type', BranchDeployment::class)->first()->destroyed_at)->not->toBeNull()
        ->and(DatasetClone::where('owner_id', $busy->id)->first()->destroyed_at)->toBeNull()
        ->and($v1->fresh()->status)->toBe(DatasetVersionStatus::Ready)
        ->and($reclaimed)->toBe(2);
});

it('deletes the old snapshot at the sweep once the last copy of it is released', function () {
    $dataset = withReadyDataset($this->repository);
    $v1 = DatasetVersion::first();
    stoppedThreadWithCopy($this->repository);
    publishNewVersion($dataset);
    fakeStoppedIncus();

    app(DatasetSweep::class)->run();

    expect($v1->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

/** A preview with a copy of the first version, and a second version that is current now. */
function previewWithOldCopy(Repository $repository, DeploymentStatus $status): BranchDeployment
{
    $deployment = BranchDeployment::factory()->create(['repository_id' => $repository->id, 'container_name' => 'deploy-9', 'status' => $status]);
    Process::fake();
    app(DatasetClones::class)->attach($deployment, $repository, 'deploy-9');
    publishNewVersion(Dataset::first());
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $resolver->shouldReceive('manifestFor')->andReturn([]);
    app()->instance(PreviewManifestResolver::class, $resolver);
    Http::fake(['*' => Http::response('ok')]);

    return $deployment;
}

function fakePreviewIncus(string $status): void
{
    Process::swap(new ProcessFactory);
    Process::fake(function ($process) use ($status) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return match (true) {
            str_starts_with($command, 'incus info') => Process::result("Status: {$status}\n"),
            str_starts_with($command, 'incus list') => Process::result('deploy-9,10.0.0.5 (eth0)'),
            str_contains($command, 'volume show') => Process::result(exitCode: 1),
            default => Process::result(),
        };
    });
}

it('wakes a sleeping preview with the current data', function () {
    withReadyDataset($this->repository);
    $deployment = previewWithOldCopy($this->repository, DeploymentStatus::Starting);
    fakePreviewIncus('STOPPED');

    app(DeploymentContainerManager::class)->start($deployment);

    $position = fn (string $needle): int => (int) array_key_first(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, $needle)));
    expect(DatasetClone::first()->dataset_version_id)->toBe(DatasetVersion::where('version', 'v2')->value('id'))
        ->and($position('device add deploy-9 data disk'))->toBeLessThan($position('incus start deploy-9'));
});

it('changes no disk when start is called on a running preview', function () {
    withReadyDataset($this->repository);
    $deployment = previewWithOldCopy($this->repository, DeploymentStatus::Running);
    fakePreviewIncus('RUNNING');

    app(DeploymentContainerManager::class)->start($deployment);

    expect(datasetCommandCount('device'))->toBe(0)
        ->and(datasetCommandCount('storage volume'))->toBe(0)
        ->and(DatasetClone::first()->dataset_version_id)->toBe(DatasetVersion::where('version', 'v1')->value('id'));
});

it('releases nothing from a sleeping preview while a start holds its container lock', function () {
    withReadyDataset($this->repository);
    $deployment = previewWithOldCopy($this->repository, DeploymentStatus::Hibernated);
    fakePreviewIncus('STOPPED');
    Cache::lock("deployment-container:{$deployment->id}", 60)->get();

    expect(app(DeploymentContainerManager::class)->releaseStaleData($deployment))->toBeFalse()
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();
});

it('never starts a preview without its container lock: it runs on when the container runs already', function () {
    withReadyDataset($this->repository);
    $deployment = previewWithOldCopy($this->repository, DeploymentStatus::Running);
    config(['yak.deployments.container_lock_wait_seconds' => 1]);
    Sleep::fake(syncWithCarbon: true);
    fakePreviewIncus('RUNNING');
    $lock = Cache::lock("deployment-container:{$deployment->id}", 60);
    $lock->get();

    app(DeploymentContainerManager::class)->start($deployment);

    expect(datasetCommandCount('incus start'))->toBe(0)
        ->and(datasetCommandCount('device'))->toBe(0);
});

it('waits for the container lock a few times and then fails with a sentence, never at the first try', function () {
    withReadyDataset($this->repository);
    $deployment = previewWithOldCopy($this->repository, DeploymentStatus::Starting);
    config(['yak.deployments.container_lock_wait_seconds' => 15, 'yak.deployments.container_lock_budget_seconds' => 120]);
    $this->travelTo(now());
    $startedAt = now();
    Sleep::fake(syncWithCarbon: true);
    fakePreviewIncus('STOPPED');
    Cache::lock("deployment-container:{$deployment->id}", 600)->get();

    expect(fn () => app(DeploymentContainerManager::class)->start($deployment))->toThrow(RuntimeException::class, 'within 120 seconds');
    expect(datasetCommandCount('incus start'))->toBe(0)
        ->and(now()->diffInSeconds($startedAt, true))->toBeLessThanOrEqual(120)
        ->and(datasetCommandCount('incus info'))->toBeGreaterThan(2);
});

it('settles the folder of a new preview copy at its first start', function () {
    withReadyDataset($this->repository);
    $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'container_name' => 'deploy-9', 'status' => DeploymentStatus::Starting]);
    Process::fake();
    app(DeploymentContainerManager::class)->createFromTemplate($deployment);
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $resolver->shouldReceive('manifestFor')->andReturn([]);
    app()->instance(PreviewManifestResolver::class, $resolver);
    Http::fake(['*' => Http::response('ok')]);
    fakePreviewIncus('STOPPED');

    app(DeploymentContainerManager::class)->start($deployment);

    expect(datasetCommandCount('stat -c %U'))->toBe(1)
        ->and(DatasetClone::first()->settled_at)->not->toBeNull();
});

it('takes a withheld copy off before a start that only saves work, and gives no newer data there', function () {
    $directory = sys_get_temp_dir() . '/yak-dataset-' . uniqid();
    mkdir($directory, 0777, true);
    $git = LocalGitSandboxManager::withRepository($directory);
    app()->instance(SandboxManager::class, $git);
    $dataset = withReadyDataset($this->repository);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'yak-thread-77', 'sandbox_state' => ThreadSandboxState::Stopped, 'runner_state' => RunnerState::None, 'branch' => $git->branch]);
    simulateIncus();
    app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-77');
    publishNewVersion($dataset);
    $dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus = simulateIncus(['yak-clone-thread-' . $thread->id], 'yak-clone-thread-' . $thread->id);

    app(ThreadSandbox::class)->destroy($thread);

    expect($incus->disk)->toBeNull()
        ->and(array_column($git->calls, 'operation'))->toContain('start');

    expect(datasetCommandCount('volume copy'))->toBe(0);
    File::deleteDirectory($directory);
});

it('sweeps a copy whose owner is gone and goes on with the rest when one copy fails', function () {
    $dataset = withReadyDataset($this->repository);
    $v1 = DatasetVersion::first();
    $gone = DatasetClone::factory()->create(['dataset_version_id' => $v1->id, 'owner_id' => 9001, 'volume_name' => 'yak-clone-thread-9001', 'container_name' => 'gone']);
    $thread = stoppedThreadWithCopy($this->repository);
    publishNewVersion($dataset);
    $incus = simulateIncus(['yak-clone-thread-9001', 'yak-clone-thread-' . $thread->id]);
    $incus->failFrom = null;
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => match (true) {
        str_contains(implode(' ', (array) $process->command), 'info gone') => Process::result(errorOutput: 'Error: Failed to fetch instance "gone" in project "default": Instance not found', exitCode: 1),
        str_contains(implode(' ', (array) $process->command), 'yak-clone-thread-9001') => Process::result(errorOutput: 'busy', exitCode: 1),
        str_starts_with(implode(' ', (array) $process->command), 'incus info') => Process::result("Status: STOPPED\n"),
        str_contains(implode(' ', (array) $process->command), 'volume list') => Process::result('[]'),
        default => Process::result(),
    });

    app(DatasetSweep::class)->run();

    expect(DatasetClone::where('owner_id', $thread->id)->first()->destroyed_at)->not->toBeNull();
});

it('deletes only left-over clone volumes that are old, matched by name, named by no live row and not in use', function () {
    withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    $live = 'yak-clone-thread-' . $thread->id;
    $incus = simulateIncus([$live, 'yak-clone-thread-501', 'yak-clone-thread-502-next', 'yak-clone-preview-503', 'yak-clone-thread-504', 'yak-clone-thread-505x', 'yak-clone-thread-7777', 'yak-data-acme-app', 'yak-clone-thread-506'], 'yak-clone-thread-506');
    $incus->volumes['yak-clone-thread-504'] = now()->subMinutes(10)->toIso8601ZuluString();

    app(DatasetSweep::class)->run();

    expect(array_keys($incus->volumes))->toEqualCanonicalizing([$live, 'yak-clone-thread-504', 'yak-clone-thread-505x', 'yak-data-acme-app', 'yak-clone-thread-506']);
});

it('never deletes a main volume, and warns once a day about an old one that no dataset row names', function () {
    withReadyDataset($this->repository);
    $incus = simulateIncus(['yak-data-acme-app', 'yak-data-77-gone', 'yak-data-78-new', 'yak-data-notmine']);
    $incus->volumes['yak-data-78-new'] = now()->subMinutes(10)->toIso8601ZuluString();
    Log::spy();

    app(DatasetSweep::class)->run();
    app(DatasetSweep::class)->run();

    expect(array_keys($incus->volumes))->toEqualCanonicalizing(['yak-data-acme-app', 'yak-data-77-gone', 'yak-data-78-new', 'yak-data-notmine']);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => ($context['volume'] ?? null) === 'yak-data-77-gone' && str_contains($message, 'no dataset names it'))->once();
    Log::shouldNotHaveReceived('warning', fn (string $message, array $context = []) => in_array($context['volume'] ?? null, ['yak-data-acme-app', 'yak-data-78-new'], true));
});

it('deletes no left-over volume when the volume list cannot be read', function () {
    withReadyDataset($this->repository);
    $incus = simulateIncus(['yak-clone-thread-501']);
    $incus->listFails = true;

    app(DatasetSweep::class)->run();

    expect($incus->volumes)->toHaveKey('yak-clone-thread-501');
});

function previewStartedWithSettleFailures(int $failures): array
{
    $deployment = BranchDeployment::factory()->create(['repository_id' => test()->repository->id, 'container_name' => 'deploy-9', 'status' => DeploymentStatus::Starting]);
    Process::fake();
    app(DeploymentContainerManager::class)->createFromTemplate($deployment);
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $resolver->shouldReceive('manifestFor')->andReturn([]);
    app()->instance(PreviewManifestResolver::class, $resolver);
    $seen = ['settledAtProbe' => null];
    Http::fake(function () use (&$seen) {
        $seen['settledAtProbe'] = datasetCommandCount('stat -c %U');

        return Http::response('ok');
    });
    Process::swap(new ProcessFactory);
    $remaining = $failures;
    Process::fake(function ($process) use (&$remaining) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return match (true) {
            str_contains($command, 'stat -c %U') && $remaining-- > 0 => Process::result(errorOutput: 'Error: Instance is not running', exitCode: 1),
            str_starts_with($command, 'incus info') => Process::result("Status: STOPPED\n"),
            str_starts_with($command, 'incus list') => Process::result('deploy-9,10.0.0.5 (eth0)'),
            str_contains($command, 'volume show') => Process::result(exitCode: 1),
            default => Process::result(),
        };
    });

    app(DeploymentContainerManager::class)->start($deployment);

    return $seen;
}

it('settles a preview right after the start, before the cold start', function () {
    withReadyDataset($this->repository);

    $seen = previewStartedWithSettleFailures(0);

    expect($seen['settledAtProbe'])->toBe(1)
        ->and(datasetCommandCount('stat -c %U'))->toBe(1)
        ->and(DatasetClone::first()->settled_at)->not->toBeNull();
});

it('settles a preview once more after the health probe when the first try failed', function () {
    withReadyDataset($this->repository);

    $seen = previewStartedWithSettleFailures(1);

    expect($seen['settledAtProbe'])->toBe(1)
        ->and(datasetCommandCount('stat -c %U'))->toBe(2)
        ->and(DatasetClone::first()->settled_at)->not->toBeNull();
});

it('leaves settled_at empty when both tries failed', function () {
    withReadyDataset($this->repository);

    previewStartedWithSettleFailures(2);

    expect(DatasetClone::first()->settled_at)->toBeNull();
});

/** A destroy whose data copy cannot leave holds the work; one more try a day after the first failure goes on. */
function destroyAfterDataStuckForADay(Thread $thread, stdClass $incus, array $failOnce): void
{
    app(ThreadSandbox::class)->destroy($thread);
    Carbon\Carbon::setTestNow(now()->addHours(25));
    $incus->failOnce = $failOnce;
    app(ThreadSandbox::class)->destroy($thread->fresh());
}

it('destroys a thread whose withheld copy could not leave for a day, says it could not be checked for unsaved work, and deletes both volume names', function (string $status, array $failOnce) {
    $directory = sys_get_temp_dir() . '/yak-dataset-' . uniqid();
    mkdir($directory, 0777, true);
    $git = LocalGitSandboxManager::withRepository($directory);
    app()->instance(SandboxManager::class, $git);
    withReadyDataset($this->repository);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'yak-thread-77', 'sandbox_state' => ThreadSandboxState::Stopped, 'runner_state' => RunnerState::None, 'branch' => $git->branch]);
    simulateIncus();
    app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-77');
    Dataset::first()->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus = simulateIncus(['yak-clone-thread-' . $thread->id], 'yak-clone-thread-' . $thread->id, $status);
    $incus->failOnce = $failOnce;

    destroyAfterDataStuckForADay($thread, $incus, $failOnce);

    $operations = array_column($git->calls, 'operation');
    expect($operations)->toContain('destroy')->not->toContain('start')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBe('The sandbox was deleted and could not be checked for unsaved work first, because a data copy that Yak may not keep could not be removed: the repository is public and its data was downloaded with a login.');
    File::deleteDirectory($directory);
})->with([
    'disk cannot leave' => ['STOPPED', ['device remove']],
    'state unknown' => ['ERROR', []],
]);

/** A stopped thread with a withheld copy that cannot leave; returns the incus fake and the sandbox manager. */
function threadWithStuckCopy(int $number, string $managerClass = LocalGitSandboxManager::class): array
{
    $directory = sys_get_temp_dir() . '/yak-dataset-' . uniqid();
    mkdir($directory, 0777, true);
    $git = $managerClass::withRepository($directory);
    app()->instance(SandboxManager::class, $git);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => "yak-thread-{$number}", 'sandbox_state' => ThreadSandboxState::Stopped, 'runner_state' => RunnerState::None, 'branch' => $git->branch]);
    simulateIncus();
    app(DatasetClones::class)->attach($thread, test()->repository, "yak-thread-{$number}");
    Dataset::first()->update(['secret_names' => ['DATA_TOKEN']]);
    test()->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus = simulateIncus(['yak-clone-thread-' . $thread->id], 'yak-clone-thread-' . $thread->id);
    $incus->failOnce = ['device remove'];

    return [$thread, $incus, $git, $directory];
}

it('holds a thread sandbox and its work when the data copy cannot leave for the first time, and writes no notice', function () {
    withReadyDataset($this->repository);
    [$thread, $incus, $git, $directory] = threadWithStuckCopy(80);

    app(ThreadSandbox::class)->destroy($thread);

    expect(array_column($git->calls, 'operation'))->not->toContain('destroy')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();

    $incus->failOnce = [];
    app(ThreadSandbox::class)->destroy($thread->fresh());
    expect(array_column($git->calls, 'operation'))->not->toContain('destroy');
    File::deleteDirectory($directory);
});

it('writes no notice when the destroy itself fails after a day of failures', function () {
    withReadyDataset($this->repository);
    $failing = new class extends LocalGitSandboxManager
    {
        public function destroy(Thread $thread): void
        {
            throw new RuntimeException('incus is down');
        }
    };
    [$thread, $incus, $git, $directory] = threadWithStuckCopy(81, $failing::class);

    expect(fn () => destroyAfterDataStuckForADay($thread, $incus, ['device remove']))->toThrow(RuntimeException::class, 'incus is down');

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();
    File::deleteDirectory($directory);
});

it('says the mount path is refused when a copy on such a path cannot leave before a destroy', function () {
    $directory = sys_get_temp_dir() . '/yak-dataset-' . uniqid();
    mkdir($directory, 0777, true);
    $git = LocalGitSandboxManager::withRepository($directory);
    app()->instance(SandboxManager::class, $git);
    withReadyDataset($this->repository);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'yak-thread-78', 'sandbox_state' => ThreadSandboxState::Stopped, 'runner_state' => RunnerState::None, 'branch' => $git->branch]);
    simulateIncus();
    app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-78');
    DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    $incus = simulateIncus(['yak-clone-thread-' . $thread->id], 'yak-clone-thread-' . $thread->id);
    $incus->failOnce = ['device remove'];

    destroyAfterDataStuckForADay($thread, $incus, ['device remove']);

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBe('The sandbox was deleted and could not be checked for unsaved work first, because a data copy that Yak may not keep could not be removed: its mount path is no longer allowed.');
    File::deleteDirectory($directory);
});

it('names the withheld reason first when a copy is withheld and on a refused path', function () {
    $directory = sys_get_temp_dir() . '/yak-dataset-' . uniqid();
    mkdir($directory, 0777, true);
    $git = LocalGitSandboxManager::withRepository($directory);
    app()->instance(SandboxManager::class, $git);
    withReadyDataset($this->repository);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'yak-thread-79', 'sandbox_state' => ThreadSandboxState::Stopped, 'runner_state' => RunnerState::None, 'branch' => $git->branch]);
    simulateIncus();
    app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-79');
    DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    Dataset::first()->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus = simulateIncus(['yak-clone-thread-' . $thread->id], 'yak-clone-thread-' . $thread->id);
    $incus->failOnce = ['device remove'];

    destroyAfterDataStuckForADay($thread, $incus, ['device remove']);

    expect($thread->fresh()->sandbox_deleted_unchecked_reason)->toBe('The sandbox was deleted and could not be checked for unsaved work first, because a data copy that Yak may not keep could not be removed: the repository is public and its data was downloaded with a login, and its mount path is no longer allowed.');
    File::deleteDirectory($directory);
});

it('clears the deleted-unchecked sentence when the sandbox is restored or started again', function () {
    $thread = destroyedRestorableThread();
    $thread->update(['sandbox_deleted_unchecked_reason' => 'deleted']);
    Process::fake();

    app(SandboxRestorer::class)->restore($thread);

    expect($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();

    $stopped = stoppedThreadWithCopy($this->repository);
    $stopped->update(['sandbox_deleted_unchecked_reason' => 'deleted']);
    fakeStoppedIncus();

    app(ThreadSandbox::class)->ensureAwake($stopped);

    expect($stopped->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();
});

it('treats a container as gone only on a not found answer, and never detaches on an unclear one', function (string $error, bool $isReleased) {
    withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_starts_with(implode(' ', (array) $process->command), 'incus info')
        ? Process::result(errorOutput: $error, exitCode: 1)
        : Process::result());

    app(DatasetSweep::class)->run();

    expect(DatasetClone::first()->destroyed_at !== null)->toBe($isReleased)
        ->and(datasetCommandCount('device remove') > 0)->toBe($isReleased);
})->with([
    'not found' => ['Error: Failed to fetch instance "yak-thread-88" in project "default": Instance not found', true],
    'timeout' => ['The command timed out.', false],
    'empty' => ['', false],
    'database busy' => ['Error: connection refused', false],
]);

it('logs once per sweep the volume of a copy whose owner is gone while its container lives', function () {
    withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    Thread::withoutGlobalScopes()->whereKey($thread->id)->delete();
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_starts_with(implode(' ', (array) $process->command), 'incus info') ? Process::result("Status: RUNNING\n") : Process::result());
    Log::spy();

    app(DatasetSweep::class)->run();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'owner is gone') && $context['volume'] === 'yak-clone-thread-' . $thread->id);
    expect(DatasetClone::first()->destroyed_at)->toBeNull();
});

it('releases a row whose owner is gone only when its container is gone too', function (string $error, bool $isReleased) {
    withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    Thread::withoutGlobalScopes()->whereKey($thread->id)->delete();
    Process::swap(new ProcessFactory);
    Process::fake(fn ($process) => str_starts_with(implode(' ', (array) $process->command), 'incus info')
        ? ($error === '' ? Process::result("Status: STOPPED\n") : Process::result(errorOutput: $error, exitCode: 1))
        : Process::result());

    app(DatasetSweep::class)->run();

    expect(DatasetClone::first()->destroyed_at !== null)->toBe($isReleased);
})->with([
    'container exists' => ['', false],
    'container gone' => ['Error: Failed to fetch instance "yak-thread-88" in project "default": Instance not found', true],
    'unclear' => ['Error: connection refused', false],
]);

it('gives a limited thread no copy when its stopped sandbox starts', function () {
    withReadyDataset($this->repository);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_container' => 'yak-thread-90', 'sandbox_state' => ThreadSandboxState::Stopped, 'runner_state' => RunnerState::None]);
    Thread::whereKey($thread->id)->update(['has_public_repo_limits' => true]);
    $thread = $thread->fresh();
    simulateIncus();

    app(DatasetClones::class)->refresh($thread, $this->repository, 'yak-thread-90');

    expect(DatasetClone::count())->toBe(0);
});

it('gives a woken preview of a public repository no copy', function () {
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    withReadyDataset($this->repository);
    $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'container_name' => 'deploy-91', 'status' => DeploymentStatus::Hibernated]);
    simulateIncus();

    app(DatasetClones::class)->refresh($deployment, $this->repository, 'deploy-91');

    expect(DatasetClone::count())->toBe(0);
});

it('takes the copy of a limited thread away at its next start', function () {
    withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository, 'yak-thread-92');
    expect(DatasetClone::whereNull('destroyed_at')->count())->toBe(1);
    Thread::whereKey($thread->id)->update(['has_public_repo_limits' => true]);
    $thread = $thread->fresh();
    simulateIncus(['yak-clone-thread-' . $thread->id], 'yak-clone-thread-' . $thread->id);

    app(DatasetClones::class)->refresh($thread->fresh(), $this->repository, 'yak-thread-92');

    expect(DatasetClone::whereNull('destroyed_at')->count())->toBe(0);
});

it('does not tell the admins about a storage read failure of a paused dataset', function () {
    Mail::fake();
    User::factory()->create(['is_admin' => true]);
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'secret_names' => [], 'approved_secret_names' => [], 'next_check_at' => now()]);
    $pool = Mockery::mock(SandboxManager::class);
    $pool->shouldReceive('poolUsedPercent')->andThrow(new SandboxCommandFailed('no answer'));
    app()->instance(SandboxManager::class, $pool);
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n"]);

    app(DatasetUpdates::class)->advance($dataset);

    expect($dataset->fresh()->pause_reason)->toContain('could not be read');
    Mail::assertNothingSent();
});

it('forgets the first-failure mark once a start has moved the copy out of the way', function () {
    withReadyDataset($this->repository);
    $thread = stoppedThreadWithCopy($this->repository);
    Cache::put('thread-sandbox:data-stuck:' . $thread->id, now()->subDays(3)->getTimestamp(), 3600);
    fakeStoppedIncus();

    app(ThreadSandbox::class)->ensureAwake($thread);

    expect(Cache::has('thread-sandbox:data-stuck:' . $thread->id))->toBeFalse();
});
