<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Support\Facades\Http;

/**
 * A main thread that has been quiet for longer than the idle window, with one sub-thread.
 *
 * @return array{0: Thread, 1: Thread}
 */
function idleFamily(): array
{
    $days = (int) config('yak.threads.destroy_days') + 1;
    $root = Thread::factory()->create(['last_activity_at' => now()->subDays($days), 'branch' => 'yak/main-work']);
    YakTask::factory()->create(['thread_id' => $root->id, 'status' => TaskStatus::Success, 'pr_url' => null]);
    $child = Thread::factory()->child($root)->create(['last_activity_at' => now()->subDays($days), 'branch' => 'yak/main-work/part']);
    YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::Success, 'pr_url' => null]);

    return [$root, $child];
}

function sweepIdleThreads(): void
{
    test()->artisan('yak:close-idle-threads')->assertSuccessful();
}

it('a thread with an open pull request in a sub-thread does not close when idle', function () {
    [$root, $child] = idleFamily();
    ThreadRepository::factory()->withPullRequest(7)->create(['thread_id' => $child->id, 'repo' => $child->repo, 'role' => RepositoryRole::Primary]);

    sweepIdleThreads();

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($child->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('pull request');
});

it('a thread with changes that were not pushed does not close when idle', function () {
    [$root, $child] = idleFamily();
    $child->update(['unpushed_commits_error' => 'Push rejected', 'unpushed_commits_attempts' => 6]);

    sweepIdleThreads();

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($child))->toContain('not pushed');
});

it('a thread with pushed work and no pull request does not close when idle', function () {
    [$root, $child] = idleFamily();
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'role' => RepositoryRole::Primary, 'last_pushed_sha' => 'abc123', 'pull_request_state' => null, 'pull_request_url' => null]);

    sweepIdleThreads();

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('pull request');
});

it('a thread with an open question does not close when idle', function () {
    [$root, $child] = idleFamily();
    $child->update(['open_questions' => [['id' => 'q1', 'text' => 'Which plan?']]]);

    sweepIdleThreads();

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('question');
});

it('a thread with a running turn does not close when idle', function () {
    [$root, $child] = idleFamily();
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->first()->id, 'turn_state' => TurnState::Running]);

    sweepIdleThreads();

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('running');
});

it('a thread with a request that waits does not close when idle', function () {
    [$root] = idleFamily();
    PendingSteeringMessage::query()->create(['root_task_id' => $root->tasks()->first()->id, 'text' => 'Next', 'source' => 'web', 'mode' => 'queue', 'author_user_id' => User::factory()->create()->id, 'author_name' => 'Priya Shah', 'uuid' => (string) Str::uuid()]);

    sweepIdleThreads();

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('waiting');
});

it('a family with nothing left to do closes when idle', function () {
    [$root, $child] = idleFamily();

    sweepIdleThreads();

    expect($root->refresh()->status)->toBe(ThreadStatus::Closed)->and($child->refresh()->status)->toBe(ThreadStatus::Closed);
});

it('the last merged pull request closes the family', function () {
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create();
    $rootRow = ThreadRepository::factory()->withPullRequest(1)->create(['thread_id' => $root->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary]);
    $childRow = ThreadRepository::factory()->withPullRequest(2)->create(['thread_id' => $child->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary]);
    YakTask::factory()->create(['thread_id' => $root->id, 'status' => TaskStatus::Success, 'pr_url' => $rootRow->pull_request_url, 'pr_number' => 1]);
    YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::Success, 'pr_url' => $childRow->pull_request_url, 'pr_number' => 2]);

    app(RecordPullRequestOutcome::class)->record($rootRow->pull_request_url, merged: true);

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)->and($child->refresh()->status)->toBe(ThreadStatus::Open);

    app(RecordPullRequestOutcome::class)->record($childRow->pull_request_url, merged: true);

    expect($root->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($child->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($root->close_reason)->toBe('pr_merged');
});

it('a manual close keeps branches with open pull requests', function () {
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    $root = Thread::factory()->create(['branch' => 'yak/main-work']);
    $withPullRequest = Thread::factory()->child($root)->create(['branch' => 'yak/main-work/open']);
    $plain = Thread::factory()->child($root)->create(['branch' => 'yak/main-work/plain']);
    ThreadRepository::factory()->withPullRequest(3)->create(['thread_id' => $withPullRequest->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary]);
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/acme/widgets/git/refs/heads/*' => Http::response('', 204)]);

    app(ThreadCloser::class)->close($root, 'manual');

    expect($root->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($withPullRequest->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($plain->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and(Http::recorded(fn ($request): bool => $request->method() === 'DELETE')->map(fn (array $pair): string => $pair[0]->url())->values()->all())->toBe(['https://api.github.com/repos/acme/widgets/git/refs/heads/yak/main-work/plain']);
});
