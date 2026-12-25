<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\FinishedWithoutPullRequest;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * A main thread whose work ended, with one sub-thread.
 *
 * @return array{0: Thread, 1: Thread}
 */
function endedFamily(): array
{
    $root = Thread::factory()->create(['branch' => 'yak/main-work']);
    YakTask::factory()->create(['thread_id' => $root->id, 'status' => TaskStatus::Success, 'pr_url' => null]);
    $child = Thread::factory()->child($root)->create(['branch' => 'yak/main-work/part']);
    YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::Success, 'pr_url' => null]);

    return [$root, $child];
}

it('a thread with an open pull request in a sub-thread does not close after a merge', function () {
    [$root, $child] = endedFamily();
    ThreadRepository::factory()->withPullRequest(7)->create(['thread_id' => $child->id, 'repo' => $child->repo, 'role' => RepositoryRole::Primary]);

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($child->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('pull request');
});

it('a thread with changes that were not pushed does not close after a merge', function () {
    [$root, $child] = endedFamily();
    $child->update(['unpushed_commits_error' => 'Push rejected', 'unpushed_commits_attempts' => 6]);

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($child))->toContain('not pushed');
});

it('a thread with pushed work and no pull request does not close after a merge', function () {
    [$root, $child] = endedFamily();
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'role' => RepositoryRole::Primary, 'last_pushed_sha' => 'abc123', 'pull_request_state' => null, 'pull_request_url' => null]);

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('pull request');
});

it('a thread with an open question does not close after a merge', function () {
    [$root, $child] = endedFamily();
    $child->update(['open_questions' => [['id' => 'q1', 'text' => 'Which plan?']]]);

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('question');
});

it('a thread with a question on the last task of a sub-thread does not close after a merge', function () {
    [$root, $child] = endedFamily();
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $child->id, 'pr_url' => null]);

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toBe('A question is waiting for an answer.');

    // A later task means that the question is over.
    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Success]);
    YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::Success, 'pr_url' => null]);

    expect(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toBeNull();
});

it('a thread with a running turn does not close after a merge', function () {
    [$root, $child] = endedFamily();
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->first()->id, 'turn_state' => TurnState::Running]);

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('running');
});

it('a thread with a request that waits does not close after a merge', function () {
    [$root] = endedFamily();
    PendingSteeringMessage::query()->create(['root_task_id' => $root->tasks()->first()->id, 'text' => 'Next', 'source' => 'web', 'mode' => 'queue', 'author_user_id' => User::factory()->create()->id, 'author_name' => 'Priya Shah', 'uuid' => (string) Str::uuid()]);

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($root))->toContain('waiting');
});

it('a family with nothing left to do closes after a merge', function () {
    [$root, $child] = endedFamily();

    app(ThreadCloser::class)->close($root, 'pr_merged');

    expect($root->refresh()->status)->toBe(ThreadStatus::Closed)->and($child->refresh()->status)->toBe(ThreadStatus::Closed);
});

it('the last merged pull request closes the family', function () {
    // The text about related pull requests goes to GitHub, and has its own tests.
    Queue::fake([RefreshSiblingBlocksJob::class]);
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

it('changes no reader of unpushed commits when only the deleted-unchecked sentence is set', function () {
    [$root, $child] = endedFamily();
    $child->update(['opens_pull_request' => true]);
    $answers = fn (): array => [app(ThreadFamilyWork::class)->reasonToStayOpen($root->fresh()), FinishedWithoutPullRequest::reason($child->fresh())];
    $before = $answers();

    $child->update(['sandbox_deleted_unchecked_reason' => 'The sandbox was deleted and could not be checked for unsaved work first.']);

    expect($answers())->toBe($before)
        ->and($child->fresh()->unpushed_commits_error)->toBeNull();
});
