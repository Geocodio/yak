<?php

use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\DB;

function listedRow(array $list, Thread $thread): ?array
{
    return collect([...$list['starred'], ...$list['needsYou'], ...$list['threads']])->firstWhere('id', $thread->public_id);
}

function failedThread(User $starter, string $title = 'Fix the flaky test', array $attributes = []): Thread
{
    $thread = Thread::factory()->create($attributes + ['title' => $title, 'created_by_user_id' => $starter->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Failed, 'started_by_user_id' => $starter->id]);

    return $thread;
}

it('needs you counts only what the spec lists', function () {
    $viewer = User::factory()->create();
    $other = User::factory()->create();
    $ownBlocked = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'blocked_reason' => ThreadBlockReason::AccountExpired]);
    $foreignBlocked = Thread::factory()->create(['created_by_user_id' => $other->id, 'owner_user_id' => $other->id, 'blocked_reason' => ThreadBlockReason::AccountExpired]);
    $ownFailed = failedThread($viewer);
    $yakFailed = Thread::factory()->create(['created_by_user_id' => null, 'title' => 'Nightly check']);
    YakTask::factory()->create(['thread_id' => $yakFailed->id, 'status' => TaskStatus::Failed, 'started_by_user_id' => null]);
    $foreignFailed = failedThread($other, 'Their failure');

    $list = ThreadList::for($viewer, ThreadListFilter::Everyone);

    expect(listedRow($list, $ownBlocked)['needsYouReason'])->toBe('blocked')
        ->and(listedRow($list, $foreignBlocked)['needsYouReason'])->toBeNull()
        ->and(listedRow($list, $ownFailed)['needsYouReason'])->toBe('blocked')
        ->and(listedRow($list, $yakFailed))->toMatchArray(['needsYouReason' => null, 'isFailed' => true])
        ->and(listedRow($list, $foreignFailed))->toMatchArray(['needsYouReason' => null, 'isFailed' => true])
        ->and($list['needsYouCount'])->toBe(2);
});

it('a failed sub-thread counts only after two tries', function () {
    $viewer = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $retrying = Thread::factory()->child($root)->create(['created_by_user_id' => $viewer->id, 'failure_retries' => 1]);
    $given_up = Thread::factory()->child($root)->create(['created_by_user_id' => $viewer->id, 'failure_retries' => 2]);

    foreach ([$retrying, $given_up] as $child) {
        YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::Failed, 'started_by_user_id' => $viewer->id]);
    }

    $children = collect(listedRow(ThreadList::for($viewer), $root)['children'])->keyBy('id');

    expect($children[$retrying->public_id]['needsYouReason'])->toBeNull()
        ->and($children[$retrying->public_id]['isFailed'])->toBeTrue()
        ->and($children[$given_up->public_id]['needsYouReason'])->toBe('blocked');
});

it('a question counts only for the person it is for', function () {
    $asker = User::factory()->create();
    $bystander = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $asker->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $asker->id]);

    expect(listedRow(ThreadList::for($asker, ThreadListFilter::Everyone), $thread)['needsYouReason'])->toBe('question')
        ->and(listedRow(ThreadList::for($bystander, ThreadListFilter::Everyone), $thread)['needsYouReason'])->toBeNull();
});

it('same failures become one row', function () {
    $viewer = User::factory()->create();
    $first = failedThread($viewer, 'Fix the flaky test');
    $second = failedThread($viewer, 'fix the flaky test ');
    $third = failedThread($viewer, 'Fix the flaky test');
    $different = failedThread($viewer, 'Another failure');

    $list = ThreadList::for($viewer);
    $rows = collect([...$list['needsYou'], ...$list['threads']]);

    expect($rows)->toHaveCount(2)
        ->and($rows->firstWhere('failureCount', 3)['title'])->toBe('Fix the flaky test')
        ->and($rows->firstWhere('title', 'Another failure')['failureCount'])->toBe(1)
        ->and($list['needsYouCount'])->toBe(2);
});

it('Review lists open pull requests of closed threads', function () {
    $viewer = User::factory()->create(['github_login' => 'jane']);
    $closed = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'status' => 'closed']);
    ThreadRepository::factory()->for($closed)->withPullRequest(58)->create(['pull_request_opened_at' => now()]);
    $closedWithout = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'status' => 'closed']);

    $list = ThreadList::for($viewer, ThreadListFilter::Review);
    $review = collect($list['review'])->except('needsGitHubLink')->flatten(1);

    expect($review->pluck('id')->all())->toBe([$closed->public_id])
        ->and($review->first()['review']['pullRequests'][0]['number'])->toBe(58);
});

it('rows carry the pull request numbers of the thread and its sub-threads in merge order', function () {
    $viewer = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $child = Thread::factory()->child($root)->create(['created_by_user_id' => $viewer->id]);
    ThreadRepository::factory()->for($root)->withPullRequest(8)->create(['merge_position' => 2]);
    ThreadRepository::factory()->for($child)->withPullRequest(5)->create(['repo' => 'acme/web', 'merge_position' => 1]);

    $row = listedRow(ThreadList::for($viewer), $root);

    expect(array_column($row['pullRequests'], 'number'))->toBe([5, 8])
        ->and(array_column($row['children'][0]['pullRequests'], 'number'))->toBe([5]);
});

it('the main thread row says which sub-thread asks, and the sub-thread rows still count', function () {
    $viewer = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $child = Thread::factory()->child($root)->create(['created_by_user_id' => $viewer->id, 'title' => 'Website', 'open_questions' => [['id' => 'q1', 'userId' => $viewer->id, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => ['A', 'B']]]]]]);

    $row = listedRow(ThreadList::for($viewer), $root);

    expect($row['needsYouLabel'])->toBe('Website asks you')->and($row['needsYouReason'])->toBe('question')
        ->and($row['children'][0]['needsYouReason'])->toBe('question');
});

it('a thread that began without a repository names the repository that joined it', function () {
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary]);

    expect(listedRow(ThreadList::for($viewer), $thread)['repo'])->toBe(Repository::WORKSPACE_SLUG);

    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/app', 'role' => RepositoryRole::Changes]);

    expect(listedRow(ThreadList::for($viewer), $thread)['repo'])->toBe('acme/app');
});

it('a private sibling leaks nothing', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id, 'visibility' => ThreadVisibility::Private]);
    $child = Thread::factory()->child($root)->create(['created_by_user_id' => $owner->id]);
    ThreadRepository::factory()->for($child)->withPullRequest(77)->create();

    expect(json_encode(ThreadList::for($stranger, ThreadListFilter::Everyone)))->not->toContain('77')->not->toContain($root->public_id);

    ThreadShare::query()->create(['thread_id' => $root->id, 'user_id' => $stranger->id]);

    expect(listedRow(ThreadList::for($stranger, ThreadListFilter::Everyone), $root)['pullRequests'][0]['number'])->toBe(77);
});

it('the sidebar query count does not grow with the number of rows', function () {
    $viewer = User::factory()->create();
    $queries = function () use ($viewer): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ThreadList::for($viewer);

        return count(DB::getQueryLog());
    };
    $make = function () use ($viewer): void {
        $root = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
        $child = Thread::factory()->child($root)->create(['created_by_user_id' => $viewer->id]);
        ThreadRepository::factory()->for($root)->withPullRequest(random_int(1, 999))->create();
        ThreadRepository::factory()->for($child)->withPullRequest(random_int(1, 999))->create();
        failedThread($viewer, 'Failure ' . random_int(1, 9999));
    };

    $make();
    $few = $queries();
    foreach (range(1, 5) as $ignored) {
        $make();
    }

    expect($queries())->toBe($few);
});

it('a sub-thread row carries the short name of its plan part, or a readable one without a generated ending', function () {
    $viewer = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $title = 'Show the pending invites on the dashboard';
    $planned = Thread::factory()->child($root)->create(['title' => $title, 'name' => 'app']);
    ThreadPlanPart::factory()->create(['thread_plan_id' => ThreadPlan::factory()->create(['thread_id' => $root->id])->id, 'name' => 'Web app', 'child_thread_id' => $planned->id]);
    Thread::factory()->child($root)->create(['title' => $title, 'name' => 'dashboard-odk9']);
    Thread::factory()->child($root)->create(['title' => $title, 'name' => 'invite-emails-2']);
    Thread::factory()->child($root)->create(['title' => 'Docs', 'name' => 'any-name']);

    expect(array_column(listedRow(ThreadList::for($viewer), $root)['children'], 'name'))->toBe(['Web app', 'Dashboard', 'Invite emails 2', 'Docs']);
});

it('a thread that waits for its turn says so and needs nobody', function (ThreadBlockReason $reason) {
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'blocked_reason' => $reason]);

    $row = listedRow(ThreadList::for($viewer), $thread);

    expect($row['isQueued'])->toBeTrue()->and($row['needsYouReason'])->toBeNull();
})->with([ThreadBlockReason::WaitingForSandbox, ThreadBlockReason::WaitingForAccount]);

function listedThreadWithRunningTurn(array $attributes): Thread
{
    $thread = Thread::factory()->create($attributes);
    TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    return $thread;
}

/**
 * @return array<string, array{count: int, workingCount: int}>
 */
function repoFacets(array $list): array
{
    return collect($list['facets']['repos'])->keyBy('key')->map(fn (array $facet): array => ['count' => $facet['count'], 'workingCount' => $facet['workingCount']])->all();
}

it('marks a repository as working only where a running thread works', function () {
    $viewer = User::factory()->create();
    $idleRoot = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'repo' => 'acme/app']);
    listedThreadWithRunningTurn(['parent_thread_id' => $idleRoot->id, 'created_by_user_id' => $viewer->id, 'repo' => 'acme/docs']);
    $runningRoot = listedThreadWithRunningTurn(['created_by_user_id' => $viewer->id, 'repo' => 'acme/web']);
    Thread::factory()->child($runningRoot)->create(['created_by_user_id' => $viewer->id, 'repo' => 'acme/site']);

    expect(repoFacets(ThreadList::for($viewer)))->toBe([
        'acme/app' => ['count' => 1, 'workingCount' => 0],
        'acme/docs' => ['count' => 1, 'workingCount' => 1],
        'acme/site' => ['count' => 1, 'workingCount' => 0],
        'acme/web' => ['count' => 1, 'workingCount' => 1],
    ]);
});

it('counts and filters a repository a thread changes, but not one it only reads', function () {
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'repo' => 'acme/app']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/docs', 'role' => RepositoryRole::Changes]);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/handbook', 'role' => RepositoryRole::Context]);

    $list = ThreadList::for($viewer, repos: ['acme/docs']);

    expect(listedRow($list, $thread))->not->toBeNull()
        ->and(array_keys(repoFacets($list)))->toBe(['acme/app', 'acme/docs'])
        ->and(listedRow($list, $thread))->not->toHaveKey('repoWork');
});

it('finds a folded failure by the repository of any thread it folds', function () {
    $viewer = User::factory()->create();
    failedThread($viewer, 'Fix the flaky test', ['repo' => 'acme/app', 'last_activity_at' => now()]);
    failedThread($viewer, 'Fix the flaky test', ['repo' => 'acme/docs', 'last_activity_at' => now()->subHour()]);

    $list = ThreadList::for($viewer, repos: ['acme/docs']);
    $rows = [...$list['needsYou'], ...$list['threads']];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['failureCount'])->toBe(2)
        ->and(array_keys(repoFacets($list)))->toBe(['acme/app', 'acme/docs']);
});
