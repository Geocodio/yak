<?php

use App\Enums\DatasetRefresh;
use App\Enums\DatasetVersionStatus;
use App\Enums\GitHubVisibility;
use App\Exceptions\DatasetCommandFailed;
use App\Models\BranchDeployment;
use App\Models\DatasetClone;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Datasets\DatasetClones;
use Illuminate\Support\Facades\Log;

require_once __DIR__ . '/../../Support/DatasetCloneHelpers.php';

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $this->repository = Repository::factory()->create(['slug' => 'demo']);
    $this->dataset = dataCloneDataset($this->repository);
    $this->old = $this->dataset->currentVersion()->first();
    $this->thread = Thread::factory()->create(['repo' => 'demo']);
    $this->volume = "yak-clone-thread-{$this->thread->id}";
    $this->incus = simulateIncus();
    $this->clones = app(DatasetClones::class);
});

/** The thread holds a copy of `v1`; the recorded commands start empty. */
function dataCloneAttached(object $test): DatasetClone
{
    $clone = $test->clones->attach($test->thread, $test->repository, 'box');
    $test->incus->commands = [];

    return $clone;
}

it('swaps an older copy: new clone first, then the disk, then the old volume, and back to the first name next time', function () {
    dataCloneAttached($this);
    $second = dataClonePublish($this->dataset);

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Replaced)
        ->and($this->incus->commands)->toBe([
            'incus info box',
            "incus storage volume delete tank {$this->volume}-next",
            "incus storage volume copy tank/yak-data-demo/v2 tank/{$this->volume}-next",
            'incus config device remove box data',
            "incus config device add box data disk pool=tank source={$this->volume}-next path=/data/geo",
            "incus storage volume delete tank {$this->volume}",
            'incus storage volume snapshot delete tank yak-data-demo v1',
        ])
        ->and(DatasetClone::sole()->only(['dataset_version_id', 'volume_name']))->toBe(['dataset_version_id' => $second->id, 'volume_name' => "{$this->volume}-next"])
        ->and($this->old->fresh()->status)->toBe(DatasetVersionStatus::Retired);

    dataClonePublish($this->dataset, 'v3');
    $this->clones->refresh($this->thread, $this->repository, 'box');

    expect(DatasetClone::sole()->volume_name)->toBe($this->volume);
});

it('keeps an old snapshot while another copy uses it', function () {
    dataCloneAttached($this);
    DatasetClone::factory()->create(['dataset_version_id' => $this->old->id]);
    dataClonePublish($this->dataset);

    $this->clones->refresh($this->thread, $this->repository, 'box');

    expect(implode("\n", $this->incus->commands))->not->toContain('snapshot delete')
        ->and($this->old->fresh()->status)->toBe(DatasetVersionStatus::Ready);
});

it('runs no command for a current copy', function (Closure $change) {
    dataCloneAttached($this);
    $change($this);

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Kept)
        ->and($this->clones->releaseStale($this->thread))->toBeFalse()
        ->and($this->incus->commands)->toBe([]);
})->with([
    'nothing changed' => [fn ($test) => null],
    'the repository dropped its data block' => [fn ($test) => $test->dataset->update(['enabled_at' => null, 'pause_reason' => 'The repository no longer declares this data.'])],
    'a row without a mount path' => [function ($test) {
        DatasetClone::query()->update(['mount_path' => null]);
        $test->dataset->update(['mount_path' => '/mnt/other']);
    }],
]);

it('gives a sandbox that started without data a copy, after clearing what a stopped run left', function () {
    $this->incus->disk = 'left-over';

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Attached)
        ->and($this->incus->commands)->toBe([
            'incus info box',
            'incus config device remove box data',
            "incus storage volume delete tank {$this->volume}",
            "incus storage volume delete tank {$this->volume}-next",
            "incus storage volume copy tank/yak-data-demo/v1 tank/{$this->volume}",
            "incus config device add box data disk pool=tank source={$this->volume} path=/data/geo",
        ])
        ->and(DatasetClone::count())->toBe(1);
});

it('changes nothing on a container that is not stopped', function (string $status) {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $this->incus->status = $status;

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Kept)
        ->and($this->clones->releaseStale($this->thread))->toBeFalse()
        ->and($this->incus->commands)->toBe(['incus info box', 'incus info box'])
        ->and(DatasetClone::sole()->destroyed_at)->toBeNull();
})->with(['RUNNING', 'FROZEN', 'ERROR']);

it('gives no newer data when only saved work is wanted', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);

    expect($this->clones->refresh($this->thread, $this->repository, 'box', mayChangeData: false))->toBe(DatasetRefresh::Kept)
        ->and($this->clones->refresh(Thread::factory()->create(['repo' => 'demo']), $this->repository, 'other-box', mayChangeData: false))->toBe(DatasetRefresh::None)
        ->and($this->incus->commands)->toBe([]);
});

it('replaces a copy whose mount path is not the one of the dataset now', function () {
    dataCloneAttached($this);
    $this->dataset->update(['mount_path' => '/mnt/other']);

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Replaced)
        ->and($this->incus->path)->toBe('/mnt/other')
        ->and(DatasetClone::sole()->mount_path)->toBe('/mnt/other');
});

it('clears a row that names another container before the new copy', function () {
    dataCloneAttached($this);
    $this->incus->disk = null;

    expect($this->clones->refresh($this->thread, $this->repository, 'new-box'))->toBe(DatasetRefresh::Replaced)
        ->and(DatasetClone::sole()->container_name)->toBe('new-box')
        ->and($this->incus->disk)->toBe($this->volume);
});

it('keeps the old copy with its disk when a step before the swap fails', function (string $failing) {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $this->incus->failOn = [$failing];
    Log::spy();

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Kept)
        ->and($this->incus->disk)->toBe($this->volume)
        ->and(array_keys($this->incus->volumes))->toBe([$this->volume])
        ->and(DatasetClone::sole()->only(['dataset_version_id', 'destroyed_at']))->toBe(['dataset_version_id' => $this->old->id, 'destroyed_at' => null]);
    Log::shouldHaveReceived('warning')->once();
})->with(['volume copy', 'device remove']);

it('leaves the sandbox without data, and a row that says so, when the new disk cannot be added', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $this->incus->failOn = ['device add'];

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::None)
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull()
        ->and($this->incus->volumes)->toBe([])
        ->and($this->old->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

it('detaches first when the next volume name is in use, and the row then says there is no disk', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $this->incus->volumes["{$this->volume}-next"] = now()->toIso8601ZuluString();
    $this->incus->disk = "{$this->volume}-next";
    $this->incus->failOn = ['volume copy'];

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::None)
        ->and($this->incus->disk)->toBeNull()
        ->and($this->incus->volumes)->not->toHaveKey("{$this->volume}-next")
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull();
});

it('puts the row and the disk right at the next start, wherever a swap was cut off', function (int $command) {
    dataCloneAttached($this);
    $second = dataClonePublish($this->dataset);
    $this->incus->failFrom = $command;
    $this->clones->refresh($this->thread, $this->repository, 'box');
    $this->incus->failFrom = null;

    $this->clones->refresh($this->thread, $this->repository, 'box');

    $row = DatasetClone::sole();
    expect($row->only(['dataset_version_id', 'destroyed_at']))->toBe(['dataset_version_id' => $second->id, 'destroyed_at' => null])
        ->and($this->incus->disk)->toBe($row->volume_name)
        ->and($this->incus->volumes)->toHaveKey($row->volume_name)
        // At most the old volume is left; no row names it and the sweep deletes it.
        ->and(count($this->incus->volumes))->toBeLessThanOrEqual(2);
})->with([1, 2, 3, 4, 5, 6, 7]);

it('takes a login copy away once the repository is public, and fails the start until that works', function () {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    dataCloneAttached($this);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $this->incus->failOn = ['device remove'];

    expect(fn () => $this->clones->refresh($this->thread, $this->repository, 'box'))->toThrow(DatasetCommandFailed::class)
        ->and(DatasetClone::sole()->destroyed_at)->toBeNull();

    $this->incus->failOn = [];
    $this->incus->commands = [];

    expect($this->clones->refresh($this->thread, $this->repository, 'box', mayChangeData: false))->toBe(DatasetRefresh::None)
        ->and($this->incus->commands)->toBe([
            'incus info box',
            'incus config device remove box data',
            "incus storage volume delete tank {$this->volume}",
            "incus storage volume delete tank {$this->volume}-next",
        ]);
});

it('keeps a copy that may not stay while the container runs, and fails the start when its state is unknown', function (string $status, bool $fails) {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    dataCloneAttached($this);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $this->incus->status = $status;
    $run = fn () => $this->clones->refresh($this->thread, $this->repository, 'box');

    $fails ? expect($run)->toThrow(DatasetCommandFailed::class, 'The state of box is not known') : expect($run())->toBe(DatasetRefresh::Kept);
    expect(DatasetClone::sole()->destroyed_at)->toBeNull()
        ->and($this->incus->disk)->toBe($this->volume);
})->with([['RUNNING', false], ['FROZEN', false], ['ERROR', true]]);

it('takes a stray disk of withheld data off a stopped container only', function (string $status, ?string $disk) {
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $this->incus->disk = 'stray';
    $this->incus->status = $status;

    $this->clones->refresh($this->thread, $this->repository, 'box');

    expect($this->incus->disk)->toBe($disk);
})->with([['STOPPED', null], ['RUNNING', 'stray']]);

it('replaces nothing when the mount path of the dataset is not allowed any more', function () {
    dataCloneAttached($this);
    $this->dataset->update(['mount_path' => '/etc/yak']);

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Kept)
        ->and($this->incus->commands)->toBe(['incus info box'])
        ->and($this->incus->disk)->toBe($this->volume);
});

it('takes a copy on a path that is not allowed off a stopped container only, and never settles it', function (string $status, DatasetRefresh $result, bool $isRemoved) {
    dataCloneAttached($this);
    DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    $this->incus->status = $status;

    expect($this->clones->reasonsCopyMayNotStay($this->thread))->toBe(['its mount path is no longer allowed'])
        ->and($this->clones->settleStarted($this->thread, 'box'))->toBeFalse()
        ->and($this->incus->commands)->toBe([])
        ->and($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe($result)
        ->and($this->incus->disk === null)->toBe($isRemoved)
        ->and(DatasetClone::sole()->destroyed_at !== null)->toBe($isRemoved)
        ->and(DatasetClone::sole()->settled_at)->toBeNull();
})->with([
    'stopped' => ['STOPPED', DatasetRefresh::None, true],
    'running' => ['RUNNING', DatasetRefresh::Kept, false],
]);

it('logs a refused mount path once for each owner and path', function () {
    $other = Thread::factory()->create(['repo' => 'demo']);
    dataCloneAttached($this);
    $this->incus->disk = null;
    $this->clones->attach($other, $this->repository, 'other-box');
    DatasetClone::query()->update(['mount_path' => '/etc/yak']);
    Log::spy();

    $this->clones->settleStarted($this->thread, 'box');
    $this->clones->settleStarted($this->thread, 'box');
    $this->clones->settleStarted($other, 'other-box');
    DatasetClone::query()->update(['mount_path' => '/etc/other']);
    $this->clones->settleStarted($this->thread, 'box');

    Log::shouldHaveReceived('warning')->times(3);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'mount path')
        && $context === ['owner' => $this->thread->getMorphClass() . ':' . $this->thread->id, 'mount_path' => '/etc/yak'])->once();
});

it('starts a swap only when a slow command still ends in time', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $this->incus->secondsPerCommand = 100;
    Log::spy();

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Kept)
        ->and($this->incus->commands)->toHaveCount(2)
        ->and($this->incus->disk)->toBe($this->volume)
        ->and(DatasetClone::sole()->destroyed_at)->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($context['error'], '(exit 0): The data step ran out of time'));
});

it('takes a slow command that ends exactly at the deadline and none that ends a second later', function (int $left, int $copies) {
    $this->clones->refresh($this->thread, $this->repository, 'box', deadline: now()->getTimestamp() + $left);

    expect(count(array_filter($this->incus->commands, fn (string $command): bool => str_contains($command, 'volume copy'))))->toBe($copies);
})->with([[120, 1], [119, 0]]);

it('keeps the deadline of the caller when the refresh attaches a fresh copy', function () {
    dataCloneAttached($this);

    expect($this->clones->refresh($this->thread, $this->repository, 'new-box', deadline: now()->getTimestamp() + 5))->toBe(DatasetRefresh::None)
        ->and(implode("\n", $this->incus->commands))->not->toContain('volume copy')->not->toContain('volume delete');
});

it('checks the deadline again before it deletes a next volume that was in use', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $this->incus->volumes["{$this->volume}-next"] = now()->toIso8601ZuluString();
    $this->incus->disk = "{$this->volume}-next";
    $this->incus->secondsPerCommand = 100;

    $this->clones->refresh($this->thread, $this->repository, 'box');

    expect($this->incus->volumes)->toHaveKey("{$this->volume}-next")
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull();
});

it('skips the clean-up deletes after the deadline and leaves the volumes to the sweep', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $this->incus->secondsPerCommand = 70;
    $this->incus->failOn = ['device add'];

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::None)
        ->and(array_keys($this->incus->volumes))->toBe([$this->volume, "{$this->volume}-next"])
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull();
});

it('releases an old copy of a stopped container and deletes the snapshot nobody uses', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);

    expect($this->clones->releaseStale($this->thread))->toBeTrue()
        ->and($this->incus->disk)->toBeNull()
        ->and($this->incus->volumes)->toBe([])
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull()
        ->and($this->old->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

it('releases a current copy of a stopped container when the data is withheld', function () {
    dataCloneAttached($this);
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);

    expect($this->clones->releaseStale($this->thread))->toBeTrue()
        ->and($this->incus->disk)->toBeNull()
        ->and($this->incus->volumes)->toBe([])
        ->and(DatasetClone::sole()->destroyed_at)->not->toBeNull()
        ->and($this->old->fresh()->status)->toBe(DatasetVersionStatus::Ready);
});

it('gives a copied sub-thread its own clone of the version its parent holds, after the parent disk leaves', function () {
    dataCloneAttached($this);
    dataClonePublish($this->dataset);
    $child = Thread::factory()->create(['repo' => 'demo']);
    $this->incus->disk = $this->volume;

    $this->clones->giveOwnCopy($this->thread, $child, 'child-box');

    expect($this->incus->commands)->toBe([
        'incus config device remove child-box data',
        "incus storage volume delete tank yak-clone-thread-{$child->id}",
        "incus storage volume copy tank/yak-data-demo/v1 tank/yak-clone-thread-{$child->id}",
        "incus config device add child-box data disk pool=tank source=yak-clone-thread-{$child->id} path=/data/geo",
    ])
        ->and(DatasetClone::where('owner_id', $child->id)->value('dataset_version_id'))->toBe($this->old->id);
});

it('starts a copied sub-thread without data, never with the parent disk', function (Closure $arrange) {
    dataCloneAttached($this);
    $arrange($this);
    $child = Thread::factory()->create(['repo' => 'demo']);

    $this->clones->giveOwnCopy($this->thread, $child, 'child-box');

    expect($this->incus->disk)->toBeNull()
        ->and(array_keys($this->incus->volumes))->toBe([$this->volume])
        ->and(DatasetClone::where('owner_id', $child->id)->exists())->toBeFalse();
})->with([
    'the clone fails' => [fn ($test) => $test->incus->failOn = ['volume copy']],
    'the parent holds no copy' => [fn () => DatasetClone::query()->update(['destroyed_at' => now()])],
    'the path is not allowed' => [fn ($test) => $test->dataset->update(['mount_path' => '/etc/yak'])],
    'the data is withheld' => [function ($test) {
        $test->dataset->update(['secret_names' => ['DATA_TOKEN']]);
        $test->repository->update(['github_visibility' => GitHubVisibility::Public]);
    }],
    'there is no dataset' => [function ($test) {
        DatasetClone::query()->delete();
        $test->dataset->delete();
    }],
]);

it('stops a copied sub-thread from starting when the parent disk cannot leave', function () {
    dataCloneAttached($this);
    $this->incus->failOn = ['device remove'];

    expect(fn () => $this->clones->giveOwnCopy($this->thread, Thread::factory()->create(['repo' => 'demo']), 'child-box'))->toThrow(DatasetCommandFailed::class);
});

it('settles a copy after each start until it works, and never fails the start', function () {
    $this->dataset->update(['mount_path' => '/workspace/data.v1']);
    dataCloneAttached($this);
    $this->incus->failOnce = ['stat -c %U'];

    expect($this->clones->settleStarted($this->thread, 'box'))->toBeFalse()
        ->and(DatasetClone::sole()->settled_at)->toBeNull()
        ->and($this->incus->commands)->toHaveCount(1);
    $this->incus->commands = [];

    expect($this->clones->settleStarted($this->thread, 'box'))->toBeTrue()
        ->and($this->incus->commands)->toHaveCount(2)
        ->and($this->incus->commands[0])->toContain('stat -c %U')->toEndWith('sh /workspace/data.v1')
        ->and($this->incus->commands[1])->toContain('--cwd /workspace')->toEndWith(' sh /data.v1')
        ->and(DatasetClone::sole()->settled_at->equalTo(now()))->toBeTrue();

    expect($this->clones->settleStarted($this->thread, 'box'))->toBeTrue()
        ->and($this->incus->commands)->toHaveCount(2);
});

it('writes nothing to git for a mount outside the workspace, or for a preview', function (string $path, string $model) {
    $this->dataset->update(['mount_path' => $path]);
    $owner = $model === Thread::class ? $this->thread : BranchDeployment::factory()->create(['repository_id' => $this->repository->id]);
    $this->clones->attach($owner, $this->repository, 'box');
    $this->incus->commands = [];

    expect($this->clones->settleStarted($owner, 'box'))->toBeTrue()
        ->and($this->incus->commands)->toHaveCount(1);
})->with([
    'outside the workspace' => ['/data/geo', Thread::class],
    'a preview' => ['/workspace/data', BranchDeployment::class],
]);
