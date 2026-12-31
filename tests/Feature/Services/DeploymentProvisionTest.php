<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\DeploymentStatus;
use App\Enums\TaskMode;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\BranchDeploymentProvisioner;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->thread = Thread::factory()->create();
});

function provisionedPreview(?int $pullRequest = null, ?string $headRepository = null, ?string $sha = null, string $branch = 'yak/b'): BranchDeployment
{
    return app(BranchDeploymentProvisioner::class)->provision(test()->repository, $branch, $pullRequest, $headRepository, $sha);
}

/** @param  array<string, mixed>  $attributes */
function taskOnBranch(Thread $thread, array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + ['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch_name' => 'yak/b']);
}

/** A task that the thread finds through its repository row, not through its own branch. */
function taskBesideBranch(Thread $thread): YakTask
{
    return taskOnBranch($thread, ['repo' => 'acme/other', 'branch_name' => null]);
}

/** @param  array<string, mixed>  $attributes */
function branchRow(Thread $thread, array $attributes = []): void
{
    ThreadRepository::factory()->for($thread)->create($attributes + ['repo' => 'acme/app', 'branch' => 'yak/b']);
}

it('creates one pending preview for a branch, with its own host and container', function (int $current, int $version, string $branch, bool $isLongLived) {
    $this->repository->update(['current_template_version' => $current]);

    $first = provisionedPreview(branch: $branch);

    expect($first->status)->toBe(DeploymentStatus::Pending)
        ->and($first->template_version)->toBe($version)
        ->and($first->long_lived)->toBe($isLongLived)
        ->and($first->container_name)->toMatch('/^deploy-[0-9a-hjkmnp-tv-z]{26}$/')
        ->and($first->hostname)->toStartWith('acme-app-')->toEndWith('.yak.example.com')
        ->and(provisionedPreview(branch: $branch)->id)->toBe($first->id)
        ->and(BranchDeployment::count())->toBe(1);
})->with([
    'no template yet' => [0, 1, 'yak/b', false],
    'template 5, release branch' => [5, 5, 'release/1.0', true],
]);

it('gives a second branch with the same host name a different one', function () {
    $first = provisionedPreview(branch: 'yak/b');
    $second = provisionedPreview(branch: 'yak-b');

    expect($first->hostname)->toBe('acme-app-yak-b.yak.example.com')
        ->and($second->hostname)->toStartWith('acme-app-yak-b-')->toEndWith('.yak.example.com');
});

it('makes room in the host name when an app no longer fits it', function () {
    $deployment = provisionedPreview(branch: 'yak/' . str_repeat('long', 11));
    $host = $deployment->hostname;
    $manifest = fn (string $app): PreviewManifest => PreviewManifest::fromArray(['apps' => [['name' => 'web', 'default' => true], ['name' => $app]]]);

    app(BranchDeploymentProvisioner::class)->refitHostname($deployment, $manifest('a'));
    expect($deployment->fresh()->hostname)->toBe($host);

    app(BranchDeploymentProvisioner::class)->refitHostname($deployment, $manifest(str_repeat('a', 20)));
    expect($deployment->fresh()->hostname)->not->toBe($host)
        ->and(strlen(explode('.', $deployment->fresh()->hostname)[0] . '--' . str_repeat('a', 20)))->toBeLessThanOrEqual(63);
});

it('links the latest task on the branch, but no review and no task without a thread', function () {
    taskOnBranch($this->thread);
    $latest = taskOnBranch($this->thread);
    taskOnBranch($this->thread, ['mode' => TaskMode::Review]);
    YakTask::factory()->create(['thread_id' => null, 'repo' => 'acme/app', 'branch_name' => 'yak/b']);

    expect(provisionedPreview()->yak_task_id)->toBe($latest->id);
});

it('adds a missing link later and never overwrites one', function () {
    taskOnBranch($this->thread, ['mode' => TaskMode::Review]);
    expect(provisionedPreview()->yak_task_id)->toBeNull();

    $task = taskOnBranch($this->thread);
    expect(provisionedPreview()->yak_task_id)->toBe($task->id);

    taskOnBranch($this->thread);
    expect(provisionedPreview()->yak_task_id)->toBe($task->id);
});

it('links the latest task of the thread whose repository is on the branch', function () {
    branchRow($this->thread);
    taskBesideBranch($this->thread);
    $latest = taskBesideBranch($this->thread);

    expect(provisionedPreview()->yak_task_id)->toBe($latest->id);
});

it('links nothing for a fork that reuses the branch name', function (string $headRepository, bool $isLinked) {
    $task = taskOnBranch($this->thread);

    expect(provisionedPreview(7, $headRepository, 'abc')->yak_task_id)->toBe($isLinked ? $task->id : null);
})->with([
    'a fork' => ['forker/app', false],
    'the repository itself' => ['ACME/app', true],
]);

it('takes the private thread of two on one branch', function (bool $isPrivateFirst, bool $isThroughRows) {
    // The private thread is the older one, so the newest thread alone would not pick it.
    $private = Thread::factory()->private()->create();
    $team = Thread::factory()->create();
    $tasks = [];
    foreach ($isPrivateFirst ? [$private, $team] : [$team, $private] as $thread) {
        if ($isThroughRows) {
            branchRow($thread);
        }
        $tasks[$thread->id] = $isThroughRows ? taskBesideBranch($thread) : taskOnBranch($thread);
    }

    expect(provisionedPreview()->yak_task_id)->toBe($tasks[$private->id]->id);
})->with([true, false])->with(['by task branch' => false, 'by repository row' => true]);

it('counts a repository row like a task branch', function () {
    $private = Thread::factory()->private()->create();
    taskOnBranch(Thread::factory()->create());
    branchRow($private);
    $privateTask = taskBesideBranch($private);

    expect(provisionedPreview()->yak_task_id)->toBe($privateTask->id);
});

it('lets the pull request of a task outrank a newer, a private and a row match', function () {
    $matching = taskOnBranch($this->thread, ['pr_url' => 'https://github.com/acme/app/pull/7']);
    // Newer in the same thread, but of no pull request.
    taskOnBranch($this->thread);
    $private = Thread::factory()->private()->create();
    taskOnBranch($private);
    branchRow($private, ['pull_request_url' => 'https://github.com/acme/app/pull/7']);

    expect(provisionedPreview(7, 'acme/app')->yak_task_id)->toBe($matching->id);
});

it('prefers the thread whose repository row has the pushed commit or the pull request', function (string $column, string $value) {
    $other = Thread::factory()->create();
    branchRow($this->thread, [$column => $value]);
    branchRow($other);
    $expected = taskBesideBranch($this->thread);
    // The other thread is newer and would win without the match.
    taskBesideBranch($other);

    expect(provisionedPreview(7, 'acme/app', 'abc')->yak_task_id)->toBe($expected->id);
})->with([
    ['last_pushed_sha', 'abc'],
    ['pull_request_url', 'https://github.com/acme/app/pull/7'],
]);

it('matches no row by a commit when none is known', function () {
    $other = Thread::factory()->create();
    branchRow($this->thread, ['last_pushed_sha' => null]);
    branchRow($other, ['last_pushed_sha' => 'def']);
    taskBesideBranch($this->thread);
    $newest = taskBesideBranch($other);

    expect(provisionedPreview(7, 'acme/app')->yak_task_id)->toBe($newest->id);
});
