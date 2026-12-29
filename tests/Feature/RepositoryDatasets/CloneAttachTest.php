<?php

use App\Enums\DatasetRefresh;
use App\Enums\DatasetVersionStatus;
use App\Enums\GitHubVisibility;
use App\Models\BranchDeployment;
use App\Models\DatasetClone;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Datasets\DatasetClones;
use Illuminate\Support\Facades\Log;

require_once __DIR__ . '/../../Support/DatasetCloneHelpers.php';

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $this->repository = Repository::factory()->create(['slug' => 'demo']);
    $this->dataset = dataCloneDataset($this->repository);
    $this->thread = Thread::factory()->create(['repo' => 'demo']);
    $this->volume = "yak-clone-thread-{$this->thread->id}";
    $this->incus = simulateIncus();
    $this->clones = app(DatasetClones::class);
});

it('clones the current version, attaches it and records it, and deletes both volume names once when the sandbox goes', function () {
    $clone = $this->clones->attach($this->thread, $this->repository, 'box');

    expect($this->incus->commands)->toBe([
        "incus storage volume copy tank/yak-data-demo/v1 tank/{$this->volume}",
        "incus config device add box data disk pool=tank source={$this->volume} path=/data/geo",
    ])
        ->and($clone->only(['dataset_version_id', 'volume_name', 'container_name', 'mount_path', 'settled_at', 'destroyed_at']))
        ->toBe(['dataset_version_id' => $this->dataset->current_version_id, 'volume_name' => $this->volume, 'container_name' => 'box', 'mount_path' => '/data/geo', 'settled_at' => null, 'destroyed_at' => null]);

    $old = $clone->version;
    dataClonePublish($this->dataset);
    $this->incus->commands = [];
    $this->clones->destroyFor($this->thread);
    $this->clones->destroyFor($this->thread);

    expect($this->incus->commands)->toBe([
        'incus config device remove box data',
        "incus storage volume delete tank {$this->volume}",
        "incus storage volume delete tank {$this->volume}-next",
        'incus storage volume snapshot delete tank yak-data-demo v1',
    ])
        ->and($clone->fresh()->destroyed_at->equalTo(now()))->toBeTrue()
        ->and($old->fresh()->status)->toBe(DatasetVersionStatus::Retired);
});

it('reuses the row of an owner for its next container', function (string $kind) {
    $owner = $kind === 'thread' ? $this->thread : BranchDeployment::factory()->create(['repository_id' => $this->repository->id]);

    $first = $this->clones->attach($owner, $this->repository, 'box');
    $this->clones->destroyFor($owner);
    $second = $this->clones->attach($owner, $this->repository, 'second-box');

    expect($second->id)->toBe($first->id)
        ->and($second->destroyed_at)->toBeNull()
        ->and($second->container_name)->toBe('second-box')
        ->and($this->incus->disk)->toBe(DatasetClone::volumeNameFor($owner))
        ->and(DatasetClone::count())->toBe(1);
})->with(['thread', 'preview']);

it('closes a live row and deletes its volumes before a new container gets a fresh clone', function () {
    $first = $this->clones->attach($this->thread, $this->repository, 'box');
    $this->incus->disk = null;
    $this->incus->commands = [];

    $second = $this->clones->attach($this->thread, $this->repository, 'second-box');

    expect($this->incus->commands)->toBe([
        'incus config device remove box data',
        'incus config device remove second-box data',
        "incus storage volume delete tank {$this->volume}",
        "incus storage volume delete tank {$this->volume}-next",
        "incus storage volume copy tank/yak-data-demo/v1 tank/{$this->volume}",
        "incus config device add second-box data disk pool=tank source={$this->volume} path=/data/geo",
    ])
        ->and($second->id)->toBe($first->id)
        ->and($second->container_name)->toBe('second-box');
});

it('gives no copy when the old volumes cannot be deleted, and closes the row so the next start gives one', function () {
    $first = $this->clones->attach($this->thread, $this->repository, 'box');
    $this->incus->failOn = ['volume delete'];
    Log::spy();

    expect($this->clones->attach($this->thread, $this->repository, 'box'))->toBeNull()
        ->and($first->fresh()->destroyed_at)->not->toBeNull()
        ->and($this->incus->disk)->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'the sweep deletes it') && $context['owner'] === $this->thread->getMorphClass() . ':' . $this->thread->id);

    $this->incus->failOn = [];

    expect($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::Attached)
        ->and($this->incus->disk)->toBe($this->volume)
        ->and($first->fresh()->destroyed_at)->toBeNull();
});

it('leaves no row and no volume when the clone cannot be attached', function () {
    $this->incus->failOn = ['device add'];
    Log::spy();

    expect($this->clones->attach($this->thread, $this->repository, 'box'))->toBeNull()
        ->and(DatasetClone::count())->toBe(0)
        ->and($this->incus->volumes)->toBe([]);
    Log::shouldHaveReceived('warning')->once();
});

it('runs no command for a sandbox that has no data to get', function (Closure $arrange) {
    $repository = $arrange($this);

    expect($this->clones->attach($this->thread, $repository, 'box'))->toBeNull()
        ->and($this->clones->refresh($this->thread, $repository, 'box'))->toBe(DatasetRefresh::None);
    $this->clones->destroyFor($this->thread);

    expect($this->incus->commands)->toBe([]);
})->with([
    'a repository without a dataset' => [function ($test) {
        $test->thread->update(['repo' => 'other']);

        return Repository::factory()->create(['slug' => 'other']);
    }],
    'a dataset without a version' => [function ($test) {
        $test->dataset->update(['current_version_id' => null]);

        return $test->repository;
    }],
    'an extra repository of the thread' => [function ($test) {
        ThreadRepository::factory()->create(['thread_id' => $test->thread->id, 'repo' => 'main-app', 'role' => 'primary']);

        return $test->repository;
    }],
]);

it('sends nothing for a sandbox on another server, also when it may hold no copy', function (bool $isLimited) {
    $this->clones->attach($this->thread, $this->repository, 'box');
    $remote = Thread::factory()->create(['repo' => 'demo', 'sandbox_host' => 'runner-1', 'has_public_repo_limits' => $isLimited]);
    $this->incus->commands = [];

    expect($this->clones->attach($remote, $this->repository, 'box'))->toBeNull()
        ->and($this->clones->refresh($remote, $this->repository, 'box'))->toBe(DatasetRefresh::None)
        ->and($this->clones->settleStarted($remote, 'box'))->toBeFalse();
    $this->clones->giveOwnCopy($this->thread, $remote, 'box');

    expect($this->incus->commands)->toBe([]);
})->with([false, true]);

it('gives data with a login only to a private repository, by the visibility stored now', function (array $login, ?GitHubVisibility $visibility, bool $isGiven) {
    $this->dataset->update($login);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    $loaded = Repository::find($this->repository->id);
    $this->repository->update(['github_visibility' => $visibility]);

    expect($this->clones->attach($this->thread, $loaded, 'box') !== null)->toBe($isGiven)
        ->and($this->incus->disk !== null)->toBe($isGiven);
})->with([
    'public' => [['secret_names' => ['DATA_TOKEN']], GitHubVisibility::Public, false],
    'unknown visibility' => [['secret_names' => ['DATA_TOKEN']], null, false],
    'a login used once, none in the config now' => [['secret_names' => [], 'used_login_at' => '2026-01-01 00:00:00'], GitHubVisibility::Public, false],
    'the S3 store login, private' => [['secret_names' => ['S3 store (data/demo)']], GitHubVisibility::Private, true],
    'no login, public' => [['secret_names' => []], GitHubVisibility::Public, true],
]);

it('gives a limited thread no copy and takes away the one it has', function () {
    $this->clones->attach($this->thread, $this->repository, 'box');
    Thread::whereKey($this->thread->id)->update(['has_public_repo_limits' => true]);
    $limited = $this->thread->fresh();

    expect($this->clones->reasonsCopyMayNotStay($limited))->toBe(['the sandbox of a public repository gets no data'])
        ->and($this->clones->refresh($limited, $this->repository, 'box'))->toBe(DatasetRefresh::None)
        ->and($this->incus->disk)->toBeNull()
        ->and($this->clones->attach($limited, $this->repository, 'box'))->toBeNull();
});

it('gives a preview of a public repository no copy', function () {
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $preview = BranchDeployment::factory()->create(['repository_id' => $this->repository->id]);

    expect($this->clones->refresh($preview, $this->repository, 'box'))->toBe(DatasetRefresh::None)
        ->and(DatasetClone::count())->toBe(0);
});

it('gives no copy on a stored mount path that is not allowed', function (string $path) {
    $this->dataset->update(['mount_path' => $path]);

    expect($this->clones->attach($this->thread, $this->repository, 'box'))->toBeNull()
        ->and($this->clones->refresh($this->thread, $this->repository, 'box'))->toBe(DatasetRefresh::None)
        ->and($this->incus->volumes)->toBe([])
        ->and($this->incus->disk)->toBeNull();
})->with(['/etc/yak', '/data/', '/opt/yak-runner', '/data/.git']);
