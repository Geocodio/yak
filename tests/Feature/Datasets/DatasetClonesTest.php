<?php

use App\Enums\DatasetRefresh;
use App\Enums\DatasetVersionStatus;
use App\Enums\GitHubVisibility;
use App\Exceptions\DatasetCommandFailed;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Datasets\DatasetClones;
use App\Services\Datasets\DatasetSweep;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    Process::fake();
    $this->repository = Repository::factory()->create(['slug' => 'demo']);
    $this->dataset = Dataset::factory()->create([
        'repository_id' => $this->repository->id,
        'volume_name' => 'yak-data-demo',
        'mount_path' => '/data/geo',
    ]);
    $this->v1 = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id, 'version' => 'v1', 'status' => DatasetVersionStatus::Ready]);
    $this->dataset->update(['current_version_id' => $this->v1->id]);
    $this->thread = Thread::factory()->create(['repo' => 'demo']);
    $this->clones = app(DatasetClones::class);
});

function ranCommands(): array
{
    return ranProcessCommands();
}

function countRan(string $needle): int
{
    return count(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, $needle)));
}

it('clones the current version and attaches it writable', function () {
    $clone = $this->clones->attach($this->thread, $this->repository, 'yak-thread-1');

    $commands = ranCommands();
    $id = $this->thread->id;
    expect($commands)->toBe([
        "incus storage volume copy tank/yak-data-demo/v1 tank/yak-clone-thread-{$id}",
        "incus config device add yak-thread-1 data disk pool=tank source=yak-clone-thread-{$id} path=/data/geo",
    ])
        ->and($clone->dataset_version_id)->toBe($this->v1->id)
        ->and($clone->destroyed_at)->toBeNull();
});

it('sends no data command for a sandbox on another server, also when a public repository may hold no copy', function (bool $isLimited) {
    $thread = Thread::factory()->create(['repo' => 'demo', 'sandbox_host' => 'runner-1', 'has_public_repo_limits' => $isLimited]);

    expect($this->clones->attach($thread, $this->repository, 'yak-thread-1'))->toBeNull()
        ->and($this->clones->refresh($thread, $this->repository, 'yak-thread-1'))->toBe(DatasetRefresh::None)
        ->and($this->clones->settleStarted($thread, 'yak-thread-1'))->toBeFalse();
    $this->clones->giveOwnCopy($this->thread, $thread, 'yak-thread-1');

    expect(ranCommands())->toBe([]);
})->with([false, true]);

it('does nothing for a repository without a dataset', function () {
    $other = Repository::factory()->create(['slug' => 'other']);

    expect($this->clones->attach(Thread::factory()->create(['repo' => 'other']), $other, 'c'))->toBeNull();

    Process::assertNothingRan();
});

it('does nothing while the dataset has no current version', function () {
    $this->dataset->update(['current_version_id' => null]);

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->toBeNull();

    Process::assertNothingRan();
});

it('gives an extra repository no dataset', function () {
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'main-app', 'role' => 'primary']);

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->toBeNull();

    Process::assertNothingRan();
});

it('removes the clone volume and leaves no row when the device add fails', function () {
    Process::fake([
        '*' => fn ($process) => str_contains(implode(' ', $process->command), 'device add')
            ? Process::result(errorOutput: 'busy', exitCode: 1)
            : Process::result(),
    ]);

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->toBeNull()
        ->and(DatasetClone::count())->toBe(0);

    expect(countRan('storage volume delete tank yak-clone-thread-' . $this->thread->id))->toBe(1);
});

it('keeps one row when a new container of the same thread gets its copy', function () {
    $first = $this->clones->attach($this->thread, $this->repository, 'c');
    $second = $this->clones->attach($this->thread, $this->repository, 'c');

    expect($second->id)->toBe($first->id)
        ->and(countRan('storage volume copy'))->toBe(2);
});

it('destroys a clone once and tolerates repeats', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');

    $this->clones->destroyFor($this->thread);
    $this->clones->destroyFor($this->thread);

    expect(countRan('storage volume delete'))->toBe(2)
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull();
});

it('is a no-op to destroy for an owner that never had a clone', function () {
    $this->clones->destroyFor($this->thread);

    Process::assertNothingRan();
});

it('revives the same row when a thread is restored after destroy', function () {
    $first = $this->clones->attach($this->thread, $this->repository, 'c');
    $this->clones->destroyFor($this->thread);

    $revived = $this->clones->attach($this->thread, $this->repository, 'c2');

    expect($revived->id)->toBe($first->id)
        ->and($revived->destroyed_at)->toBeNull()
        ->and($revived->container_name)->toBe('c2')
        ->and(DatasetClone::count())->toBe(1)
        ->and(countRan('storage volume copy'))->toBe(2)
        ->and(countRan('device add c2 data disk'))->toBe(1);
});

it('revives the same row when a preview is recreated', function () {
    $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id]);

    $first = $this->clones->attach($deployment, $this->repository, 'p');
    $this->clones->destroyFor($deployment);
    $revived = $this->clones->attach($deployment, $this->repository, 'p');

    expect($revived->id)->toBe($first->id)
        ->and($revived->destroyed_at)->toBeNull()
        ->and(DatasetClone::count())->toBe(1);
});

it('deletes the old version snapshot when its last clone goes', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    $v2 = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id, 'version' => 'v2', 'status' => DatasetVersionStatus::Ready]);
    $this->dataset->update(['current_version_id' => $v2->id]);

    $this->clones->destroyFor($this->thread);

    expect(countRan('snapshot delete tank yak-data-demo v1'))->toBe(1)
        ->and($this->v1->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

/**
 * Starts a new recording. Answers `incus info` with the given status, says that no volume exists unless
 * $leftVolume, and fails the commands whose text contains a needle in $failing.
 */
function fakeIncus(string $status = 'STOPPED', array $failing = [], bool $leftVolume = false): void
{
    Process::swap(new ProcessFactory);
    Process::fake(function ($process) use ($status, $failing, $leftVolume) {
        $command = implode(' ', $process->command);

        if (! $leftVolume && str_contains($command, 'volume show')) {
            return Process::result(errorOutput: 'Error: Storage pool volume not found', exitCode: 1);
        }

        foreach ($failing as $needle) {
            if (str_contains($command, $needle)) {
                return Process::result(errorOutput: 'failed', exitCode: 1);
            }
        }

        return str_starts_with($command, 'incus info') ? Process::result("Name: c\nStatus: {$status}\n") : Process::result();
    });
}

function secondVersion(): DatasetVersion
{
    $dataset = Dataset::first();
    $v2 = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v2', 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $v2->id]);

    return $v2;
}

it('swaps an older copy for the current one: new clone first, then the disk, then the old volume', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    $v2 = secondVersion();
    fakeIncus();

    $result = $this->clones->refresh($this->thread, $this->repository, 'c');

    $id = $this->thread->id;
    expect($result)->toBe(DatasetRefresh::Replaced)
        ->and(ranCommands())->toBe([
            'incus info c',
            "incus storage volume delete tank yak-clone-thread-{$id}-next",
            "incus storage volume copy tank/yak-data-demo/v2 tank/yak-clone-thread-{$id}-next",
            'incus config device remove c data',
            "incus config device add c data disk pool=tank source=yak-clone-thread-{$id}-next path=/data/geo",
            "incus storage volume delete tank yak-clone-thread-{$id}",
            'incus storage volume snapshot delete tank yak-data-demo v1',
        ])
        ->and(DatasetClone::first()->only(['dataset_version_id', 'volume_name']))->toBe(['dataset_version_id' => $v2->id, 'volume_name' => "yak-clone-thread-{$id}-next"])
        ->and($this->v1->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

it('goes back to the first volume name at the next swap', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    fakeIncus();
    $this->clones->refresh($this->thread, $this->repository, 'c');
    $v3 = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id, 'version' => 'v3', 'status' => DatasetVersionStatus::Ready]);
    $this->dataset->update(['current_version_id' => $v3->id]);

    $this->clones->refresh($this->thread, $this->repository, 'c');

    expect(DatasetClone::first()->volume_name)->toBe('yak-clone-thread-' . $this->thread->id);
});

it('keeps an old snapshot while another copy uses it', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    $other = Thread::factory()->create(['repo' => 'demo']);
    $this->clones->attach($other, $this->repository, 'c2');
    secondVersion();
    fakeIncus();

    $this->clones->refresh($this->thread, $this->repository, 'c');

    expect(countRan('snapshot delete'))->toBe(0)
        ->and($this->v1->fresh()->status)->toBe(DatasetVersionStatus::Ready);
});

it('runs no incus command for a copy that is current', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    fakeIncus();

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Kept);

    Process::assertNothingRan();
});

it('runs no incus command for a repository without data or a copy that it does not own', function () {
    $other = Repository::factory()->create(['slug' => 'other']);
    fakeIncus();

    expect($this->clones->refresh(Thread::factory()->create(['repo' => 'other']), $other, 'c'))->toBe(DatasetRefresh::None);

    Process::assertNothingRan();
});

it('gives a sandbox that started without data the current copy', function () {
    fakeIncus();

    $result = $this->clones->refresh($this->thread, $this->repository, 'c');

    $id = $this->thread->id;
    expect($result)->toBe(DatasetRefresh::Attached)
        ->and(ranCommands())->toBe([
            'incus info c',
            'incus config device remove c data',
            "incus storage volume delete tank yak-clone-thread-{$id}",
            "incus storage volume delete tank yak-clone-thread-{$id}-next",
            "incus storage volume copy tank/yak-data-demo/v1 tank/yak-clone-thread-{$id}",
            "incus config device add c data disk pool=tank source=yak-clone-thread-{$id} path=/data/geo",
        ])
        ->and(DatasetClone::count())->toBe(1);
});

it('changes nothing on a container that runs or whose status is unknown', function (string $status) {
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    fakeIncus($status);

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Kept)
        ->and(ranCommands())->toBe(['incus info c'])
        ->and(DatasetClone::first()->dataset_version_id)->toBe($this->v1->id);
})->with(['RUNNING', 'FROZEN', 'ERROR']);

it('logs a failed clone and keeps the old copy', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    fakeIncus(failing: ['volume copy']);
    Log::spy();

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Kept);

    Log::shouldHaveReceived('warning')->once();
    expect(countRan('device remove'))->toBe(0)
        ->and(DatasetClone::first()->dataset_version_id)->toBe($this->v1->id)
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();
});

it('keeps the old copy when its disk cannot be removed', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    fakeIncus(failing: ['device remove']);

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Kept)
        ->and(countRan('device add'))->toBe(0)
        ->and(countRan('storage volume delete tank yak-clone-thread-' . $this->thread->id . '-next'))->toBe(2)
        ->and(DatasetClone::first()->dataset_version_id)->toBe($this->v1->id);
});

it('leaves the sandbox with no data and a row that says so when the new disk cannot be added', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    fakeIncus(failing: ['device add']);

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::None)
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull()
        ->and($this->v1->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

it('gives no login data to a public repository or one of unknown visibility, whatever model the caller loaded', function (?GitHubVisibility $visibility) {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    $loaded = Repository::find($this->repository->id);
    $this->repository->update(['github_visibility' => $visibility]);
    fakeIncus();

    expect($this->clones->attach($this->thread, $loaded, 'c'))->toBeNull();

    fakeIncus();
    expect($this->clones->refresh($this->thread, $loaded, 'c'))->toBe(DatasetRefresh::None)
        ->and(ranCommands())->toBe(['incus info c', 'incus config device remove c data'])
        ->and(DatasetClone::count())->toBe(0);
})->with([null, GitHubVisibility::Public]);

it('gives login data to a private repository, also when the login is the S3 store', function () {
    $this->dataset->update(['secret_names' => ['S3 store (data/demo)']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    fakeIncus();

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->not->toBeNull();
});

it('gives data without a login to a public repository', function () {
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    fakeIncus();

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->not->toBeNull();
});

it('takes a login copy away at the next refresh when the repository became public', function () {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    fakeIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    fakeIncus();

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::None)
        ->and(ranCommands())->toBe([
            'incus info c',
            'incus config device remove c data',
            'incus storage volume delete tank yak-clone-thread-' . $this->thread->id,
            'incus storage volume delete tank yak-clone-thread-' . $this->thread->id . '-next',
        ])
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull();
});

it('fails the start when a login copy of a public repository cannot be taken away', function () {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    fakeIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    fakeIncus(failing: ['device remove']);

    expect(fn () => $this->clones->refresh($this->thread, $this->repository, 'c'))->toThrow(DatasetCommandFailed::class)
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();

    // The row still names the copy, so the next start tries again.
    fakeIncus();
    $this->clones->refresh($this->thread, $this->repository, 'c');
    expect(DatasetClone::first()->destroyed_at)->not->toBeNull();
});

it('releases an old copy of a stopped container and deletes the snapshot nobody uses', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    fakeIncus();

    expect($this->clones->releaseStale($this->thread))->toBeTrue()
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull()
        ->and(countRan('snapshot delete tank yak-data-demo v1'))->toBe(1);
});

it('releases nothing from a container that runs, and nothing without a stale copy', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    fakeIncus();

    expect($this->clones->releaseStale($this->thread))->toBeFalse();
    Process::assertNothingRan();

    secondVersion();
    fakeIncus('RUNNING');

    expect($this->clones->releaseStale($this->thread))->toBeFalse()
        ->and(ranCommands())->toBe(['incus info c'])
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();
});

it('gives a copied sub-thread its own clone of the parent snapshot after the parent disk leaves', function () {
    $this->clones->attach($this->thread, $this->repository, 'yak-thread-parent');
    secondVersion();
    $child = Thread::factory()->create(['repo' => 'demo']);
    fakeIncus();

    $this->clones->giveOwnCopy($this->thread, $child, 'yak-thread-child');

    expect(ranCommands())->toBe([
        'incus config device remove yak-thread-child data',
        "incus storage volume delete tank yak-clone-thread-{$child->id}",
        "incus storage volume copy tank/yak-data-demo/v1 tank/yak-clone-thread-{$child->id}",
        "incus config device add yak-thread-child data disk pool=tank source=yak-clone-thread-{$child->id} path=/data/geo",
    ])
        ->and(DatasetClone::where('owner_id', $child->id)->first()->dataset_version_id)->toBe($this->v1->id);
});

it('starts a copied sub-thread without data when its clone fails, never with the parent disk', function () {
    $this->clones->attach($this->thread, $this->repository, 'yak-thread-parent');
    $child = Thread::factory()->create(['repo' => 'demo']);
    fakeIncus(failing: ['volume copy']);

    $this->clones->giveOwnCopy($this->thread, $child, 'yak-thread-child');

    expect(countRan('device remove yak-thread-child data'))->toBe(1)
        ->and(countRan('device add'))->toBe(0)
        ->and(DatasetClone::where('owner_id', $child->id)->exists())->toBeFalse();
});

it('throws when the parent disk cannot leave the child container', function () {
    $this->clones->attach($this->thread, $this->repository, 'yak-thread-parent');
    $child = Thread::factory()->create(['repo' => 'demo']);
    fakeIncus(failing: ['device remove']);

    expect(fn () => $this->clones->giveOwnCopy($this->thread, $child, 'yak-thread-child'))->toThrow(DatasetCommandFailed::class);
});

it('gives a sub-thread no data when the parent has none, but still removes the disk', function () {
    $child = Thread::factory()->create(['repo' => 'demo']);
    fakeIncus();

    $this->clones->giveOwnCopy($this->thread, $child, 'yak-thread-child');

    expect(ranCommands())->toBe(['incus config device remove yak-thread-child data']);
});

it('makes the sandbox user own the mount folder only, and writes the pattern once', function () {
    $this->dataset->update(['mount_path' => '/workspace/data-v1']);
    $this->clones->attach($this->thread, $this->repository, 'c');
    fakeIncus();

    $this->clones->settleStarted($this->thread, 'c');

    $commands = ranCommands();
    expect($commands[0])->toContain('stat -c %U')->not->toContain('-R')->toEndWith('sh /workspace/data-v1')
        ->and($commands[1])->toContain('--cwd /workspace')->toContain('grep -qxF')->toEndWith(' sh /data-v1');
});

it('writes nothing to git for a mount outside the workspace, or for a preview', function () {
    $this->clones->attach($this->thread, $this->repository, 'c');
    $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id]);
    $this->clones->attach($deployment, $this->repository, 'p');
    fakeIncus();

    $this->clones->settleStarted($this->thread, 'c');
    $this->clones->settleStarted($deployment, 'p');

    expect(countRan('exclude'))->toBe(0)
        ->and(countRan('chown yak:yak'))->toBe(2);
});

it('never fails the start when settling the copy fails', function () {
    $this->dataset->update(['mount_path' => '/workspace/data']);
    $this->clones->attach($this->thread, $this->repository, 'c');
    Process::fake(['*' => Process::result(errorOutput: 'no', exitCode: 1)]);

    $this->clones->settleStarted($this->thread, 'c');

    expect(countRan('incus exec'))->toBe(1);
});

it('withholds data that was ever fetched with a login from a public repository, though the config has no login now', function () {
    $this->dataset->update(['secret_names' => [], 'used_login_at' => now()]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    Process::fake();

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->toBeNull();

    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    expect($this->clones->attach($this->thread, $this->repository, 'c'))->not->toBeNull();
});

it('keeps a withheld copy on a running or frozen container and fails the start when the status is unknown', function (?string $status, bool $fails) {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus = simulateIncus(['yak-clone-thread-' . $this->thread->id], 'yak-clone-thread-' . $this->thread->id, $status ?? 'ERROR');

    $run = fn () => $this->clones->refresh($this->thread, $this->repository, 'c');

    $fails ? expect($run)->toThrow(DatasetCommandFailed::class) : expect($run())->toBe(DatasetRefresh::Kept);
    expect(DatasetClone::first()->destroyed_at)->toBeNull()
        ->and($incus->disk)->not->toBeNull();
})->with([['RUNNING', false], ['FROZEN', false], [null, true], ['ERROR', true]]);

it('takes a stray data disk off a stopped container that has no live row, also when the data is withheld', function () {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus = simulateIncus(['yak-clone-thread-' . $this->thread->id], 'yak-clone-thread-' . $this->thread->id);

    $this->clones->refresh($this->thread, $this->repository, 'c');

    expect($incus->disk)->toBeNull();
});

it('runs no command for a dataset without a version and a sandbox without a row, unless the data is withheld', function () {
    $this->dataset->update(['current_version_id' => null]);
    $incus = simulateIncus(disk: 'x');

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::None)
        ->and($incus->commands)->toBe([]);
});

it('leaves a container that runs and has no live row alone', function () {
    $incus = simulateIncus(disk: 'x', status: 'RUNNING');

    $this->clones->refresh($this->thread, $this->repository, 'c');

    expect($incus->disk)->toBe('x');
});

it('deletes the volume of the next name first and keeps the old copy when the clone then fails', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    $id = $this->thread->id;
    $incus = simulateIncus(["yak-clone-thread-{$id}", "yak-clone-thread-{$id}-next"], "yak-clone-thread-{$id}");
    $incus->failFrom = 4;

    $this->clones->refresh($this->thread, $this->repository, 'c');

    expect($incus->commands[1])->toBe("incus storage volume delete tank yak-clone-thread-{$id}-next")
        ->and(DatasetClone::first()->destroyed_at)->toBeNull()
        ->and($incus->disk)->toBe("yak-clone-thread-{$id}");
});

it('detaches only when the left-over next volume is in use, and then the row says there is no disk', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    $id = $this->thread->id;
    $incus = simulateIncus(["yak-clone-thread-{$id}", "yak-clone-thread-{$id}-next"], "yak-clone-thread-{$id}-next");
    $incus->failFrom = 6;

    $this->clones->refresh($this->thread, $this->repository, 'c');

    expect($incus->disk)->toBeNull()
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull();
});

it('walks every failure point of a swap and the next start puts the row and the disk right', function (int $failFrom) {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $v2 = secondVersion();
    $id = $this->thread->id;
    $incus = simulateIncus(["yak-clone-thread-{$id}"], "yak-clone-thread-{$id}");
    $incus->failFrom = $failFrom;

    $this->clones->refresh($this->thread, $this->repository, 'c');
    $incus->failFrom = null;
    $this->clones->refresh($this->thread, $this->repository, 'c');

    $row = DatasetClone::first();
    expect($row->destroyed_at)->toBeNull()
        ->and($row->dataset_version_id)->toBe($v2->id)
        ->and($incus->disk)->toBe($row->volume_name)
        ->and($incus->volumes)->toHaveKey($row->volume_name)
        // The only thing that can be left is the old volume, which no row names; the sweep deletes it.
        ->and(count($incus->volumes))->toBeLessThanOrEqual(2);
})->with([2, 3, 4, 5, 6, 7, 8, 9]);

it('deletes both volume names when a copy goes', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $id = $this->thread->id;

    $this->clones->destroyFor($this->thread);

    expect(countRan("storage volume delete tank yak-clone-thread-{$id}-next"))->toBe(1)
        ->and(countRan("storage volume delete tank yak-clone-thread-{$id}"))->toBe(2);
});

it('clears the old volumes and gives a new copy when attach finds a live row on a new container', function () {
    simulateIncus();
    $first = $this->clones->attach($this->thread, $this->repository, 'c');
    $incus = simulateIncus(['yak-clone-thread-' . $this->thread->id]);

    $second = $this->clones->attach($this->thread, $this->repository, 'c2');

    expect($second->id)->toBe($first->id)
        ->and($second->container_name)->toBe('c2')
        ->and($incus->disk)->toBe('yak-clone-thread-' . $this->thread->id)
        ->and(countRan('volume copy'))->toBe(1);
});

it('clears a left-over volume of a sub-thread before it clones, and starts without data when that fails', function () {
    $this->clones->attach($this->thread, $this->repository, 'yak-thread-parent');
    $child = Thread::factory()->create(['repo' => 'demo']);
    $incus = simulateIncus(["yak-clone-thread-{$child->id}"], 'tank/parent-disk');

    $this->clones->giveOwnCopy($this->thread, $child, 'yak-thread-child');

    expect($incus->disk)->toBe("yak-clone-thread-{$child->id}")
        ->and(DatasetClone::where('owner_id', $child->id)->exists())->toBeTrue();
});

it('detaches the copied disk of a sub-thread also when no dataset row exists', function () {
    $other = Repository::factory()->create(['slug' => 'other']);
    $parent = Thread::factory()->create(['repo' => 'other']);
    $incus = simulateIncus(disk: 'parent-volume');

    $this->clones->giveOwnCopy($parent, Thread::factory()->create(['repo' => 'other']), 'c');

    expect($incus->disk)->toBeNull();
});

it('keeps giving the last data after the repository dropped its data block', function () {
    $this->dataset->update(['enabled_at' => null, 'pause_reason' => 'The repository no longer declares this data.']);
    simulateIncus();

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Attached);
});

it('replaces a copy whose mount path is not the one of the dataset now, and settles with the path of the row', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    expect(DatasetClone::first()->mount_path)->toBe('/data/geo');
    $this->dataset->update(['mount_path' => '/mnt/other']);
    $incus = simulateIncus(['yak-clone-thread-' . $this->thread->id], 'yak-clone-thread-' . $this->thread->id);

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Replaced)
        ->and($incus->path)->toBe('/mnt/other')
        ->and(DatasetClone::first()->mount_path)->toBe('/mnt/other');
});

it('treats a row without a mount path as the same path', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    DatasetClone::query()->update(['mount_path' => null]);
    $this->dataset->update(['mount_path' => '/mnt/other']);
    simulateIncus();

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Kept);
});

it('settles a copy after every start until it worked', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    expect(DatasetClone::first()->settled_at)->toBeNull();
    $incus = simulateIncus();
    $incus->failFrom = 1;

    $this->clones->settleStarted($this->thread, 'c');
    expect(DatasetClone::first()->settled_at)->toBeNull();

    $incus->failFrom = null;
    $this->clones->settleStarted($this->thread, 'c');
    expect(DatasetClone::first()->settled_at)->not->toBeNull();

    $before = count($incus->commands);
    $this->clones->settleStarted($this->thread, 'c');
    expect(count($incus->commands))->toBe($before);
});

it('adds a newline before the pattern when the exclude file has no final newline', function () {
    $this->dataset->update(['mount_path' => '/workspace/data']);
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $incus = simulateIncus();

    $this->clones->settleStarted($this->thread, 'c');

    expect(implode("\n", $incus->commands))->toContain('tail -c1');
});

it('closes the row when the old volumes of a new container cannot be deleted, so the next start of the same name gives a copy', function () {
    $name = 'yak-clone-thread-' . $this->thread->id;
    $first = $this->clones->attach($this->thread, $this->repository, 'c');
    $incus = simulateIncus([$name], $name);
    $incus->failOn = ['volume delete'];

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->toBeNull()
        ->and($first->fresh()->destroyed_at)->not->toBeNull()
        ->and($incus->disk)->toBeNull();

    $incus->failOn = [];

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Attached)
        ->and($incus->disk)->toBe($name)
        ->and($first->fresh()->destroyed_at)->toBeNull();
});

it('stops a swap before the clone when the deadline would pass, and keeps the old copy with its disk', function () {
    $this->travelTo(now());
    $name = 'yak-clone-thread-' . $this->thread->id;
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    $incus = simulateIncus([$name], $name);
    $incus->secondsPerCommand = 100;

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Kept)
        ->and(countRan('volume copy'))->toBe(0)
        ->and($incus->disk)->toBe($name)
        ->and(DatasetClone::first()->destroyed_at)->toBeNull();
    $this->travelBack();
});

it('gives no copy to a fresh sandbox when the deadline would pass before the volumes are cleared', function () {
    $this->travelTo(now());
    $incus = simulateIncus();
    $incus->secondsPerCommand = 200;

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::None)
        ->and(countRan('volume copy'))->toBe(0)
        ->and(DatasetClone::count())->toBe(0);
    $this->travelBack();
});

it('gives the deadline of the caller to the data step', function () {
    $this->travelTo(now());
    $incus = simulateIncus();
    $incus->secondsPerCommand = 10;

    $this->clones->refresh($this->thread, $this->repository, 'c', deadline: now()->addSeconds(5)->timestamp);

    expect(countRan('volume copy'))->toBe(0);
    $this->travelBack();
});

it('treats a row that names another container as not current and clears it before the new copy', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'old');
    $name = 'yak-clone-thread-' . $this->thread->id;
    $incus = simulateIncus([$name]);

    expect($this->clones->refresh($this->thread, $this->repository, 'new'))->toBe(DatasetRefresh::Replaced)
        ->and(DatasetClone::first()->container_name)->toBe('new')
        ->and($incus->disk)->toBe($name);
});

it('gives no copy for a stored mount path that no longer passes the rule', function (string $path) {
    $this->dataset->update(['mount_path' => $path]);
    $incus = simulateIncus();

    expect($this->clones->attach($this->thread, $this->repository, 'c'))->toBeNull()
        ->and($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::None)
        ->and(countRan('volume copy'))->toBe(0)
        ->and($incus->disk)->toBeNull();
})->with(['/etc/yak', '/data/', '/opt/yak-runner', '/data/.git']);

it('replaces nothing when the stored mount path of the dataset no longer passes the rule', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $name = 'yak-clone-thread-' . $this->thread->id;
    $this->dataset->update(['mount_path' => '/etc/yak']);
    $incus = simulateIncus([$name], $name);

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::Kept)
        ->and(countRan('volume copy'))->toBe(0);
});

it('says whether a copy was settled, and leaves settled_at empty until one works', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    $incus = simulateIncus();
    $incus->failOnce = ['stat -c %U'];

    expect($this->clones->settleStarted($this->thread, 'c'))->toBeFalse()
        ->and(DatasetClone::first()->settled_at)->toBeNull()
        ->and($this->clones->settleStarted($this->thread, 'c'))->toBeTrue()
        ->and(DatasetClone::first()->settled_at)->not->toBeNull();
});

it('gives a copied sub-thread no copy when the stored mount path no longer passes the rule', function () {
    $this->clones->attach($this->thread, $this->repository, 'yak-thread-parent');
    $this->dataset->update(['mount_path' => '/etc/yak']);
    $child = Thread::factory()->create(['repo' => 'demo']);
    $incus = simulateIncus(disk: 'parent-volume');

    $this->clones->giveOwnCopy($this->thread, $child, 'yak-thread-child');

    expect($incus->disk)->toBeNull()
        ->and(countRan('volume copy'))->toBe(0)
        ->and(DatasetClone::where('owner_id', $child->id)->exists())->toBeFalse();
});

it('takes a copy off a stopped container when the path of the copy no longer passes the rule, and leaves a running one alone', function (string $status, DatasetRefresh $result, bool $isRemoved) {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    $name = 'yak-clone-thread-' . $this->thread->id;
    $incus = simulateIncus([$name], $name, $status);

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe($result)
        ->and($incus->disk === null)->toBe($isRemoved)
        ->and(DatasetClone::first()->destroyed_at !== null)->toBe($isRemoved)
        ->and(countRan('volume copy'))->toBe(0);
})->with([
    'stopped' => ['STOPPED', DatasetRefresh::None, true],
    'running' => ['RUNNING', DatasetRefresh::Kept, false],
]);

it('never settles a copy on a path that no longer passes the rule', function () {
    $this->dataset->update(['mount_path' => '/workspace/data']);
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    DatasetClone::query()->update(['mount_path' => '/etc']);
    $incus = simulateIncus();

    expect($this->clones->settleStarted($this->thread, 'c'))->toBeFalse()
        ->and($incus->commands)->toBe([])
        ->and(DatasetClone::first()->settled_at)->toBeNull();
});

it('skips the clean-up deletes once the deadline has passed and leaves the volumes to the sweep', function () {
    $this->travelTo(now());
    $name = 'yak-clone-thread-' . $this->thread->id;
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    $incus = simulateIncus([$name], $name);
    $incus->secondsPerCommand = 70;
    $incus->failOn = ['device add'];

    expect($this->clones->refresh($this->thread, $this->repository, 'c'))->toBe(DatasetRefresh::None)
        ->and(countRan('volume copy'))->toBe(1)
        ->and(countRan("volume delete tank {$name}-next"))->toBe(1)
        ->and(array_keys($incus->volumes))->toEqualCanonicalizing([$name, "{$name}-next"])
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull();

    $incus->secondsPerCommand = 0;
    $incus->failOn = [];
    app(DatasetSweep::class)->run();

    expect($incus->volumes)->toBe([]);
    $this->travelBack();
});

it('checks the deadline before it deletes a left-over next volume that was in use', function () {
    $this->travelTo(now());
    $name = 'yak-clone-thread-' . $this->thread->id;
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    secondVersion();
    $incus = simulateIncus([$name, "{$name}-next"], "{$name}-next");
    $incus->secondsPerCommand = 100;

    $this->clones->refresh($this->thread, $this->repository, 'c');

    expect(countRan("volume delete tank {$name}-next"))->toBe(1)
        ->and(DatasetClone::first()->destroyed_at)->not->toBeNull();
    $this->travelBack();
});

it('logs a refused mount path once per owner, however often it is checked', function () {
    simulateIncus();
    $this->clones->attach($this->thread, $this->repository, 'c');
    DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    simulateIncus(status: 'RUNNING');
    Log::spy();

    $this->clones->refresh($this->thread, $this->repository, 'c');
    $this->clones->settleStarted($this->thread, 'c');
    $this->clones->settleStarted($this->thread, 'c');

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'mount path'));
});
