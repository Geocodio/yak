<?php

use App\Enums\QueuePauseReason;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Models\Artifact;
use App\Models\Device;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSnooze;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadRequestStatus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ReviewAddressHelpers.php';

function openPullRequest(Thread $thread, array $overrides = []): ThreadRepository
{
    return ThreadRepository::factory()->create([
        'thread_id' => $thread->id,
        'pull_request_state' => 'open',
        'pull_request_number' => 417,
        'pull_request_url' => 'https://github.com/acme/widgets/pull/417',
        'pull_request_head_sha' => 'abc123',
        'pull_request_mergeable_state' => 'clean',
        'ci_status' => 'passing',
        ...$overrides,
    ]);
}

function rowOf(User $user, Thread $thread): array
{
    $list = ThreadList::for($user);

    return collect([...$list['starred'], ...$list['needsYou'], ...$list['threads']])->firstWhere('id', $thread->public_id);
}

beforeEach(fn () => Http::preventStrayRequests());

it('asks the owner to review a green pull request, then calls it ready once they marked it reviewed', function () {
    $owner = User::factory()->create(['github_login' => 'Alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $repository = openPullRequest($thread);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'review_for_you', 'stateLine' => 'Checks passed · your review'])
        ->and(ThreadList::for($owner)['attentionCount'])->toBe(1);

    $repository->update(['pull_request_reviewed_marks' => ['alex' => 'abc123']]);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('ready_to_merge');

    $repository->update(['pull_request_head_sha' => 'def456']);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('review_for_you');
});

it('holds the review while Yak still reviews the head commit', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Running, 'pr_url' => 'https://github.com/acme/widgets/pull/417', 'context' => json_encode(['head_sha' => 'abc123'])]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'checks_running', 'stateLine' => 'Yak reviewing']);
});

it('is not ready to merge while Yak still works on its review', function (Closure $arrange, string $state, string $line) {
    ['thread' => $thread, 'jane' => $jane, 'review' => $review] = addressScenario();
    $head = $review->commit_sha_reviewed;
    $repository = $thread->repositories()->whereNotNull('pull_request_url')->sole();
    $repository->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_reviewed_marks' => ['jane' => $head]]);

    expect(rowOf($jane, $thread)['viewerState'])->toBe('ready_to_merge');

    $arrange($repository, $review);

    expect(rowOf($jane, $thread))->toMatchArray(['viewerState' => $state, 'stateLine' => $line]);
})->with([
    'findings wait for the fix turn to start' => [fn (ThreadRepository $repository, PrReview $review) => addressFinding($review), 'working', 'Fixing review feedback'],
    'the last fix turn is being finished' => [fn (ThreadRepository $repository) => $repository->update(['review_fix_run_id' => 1]), 'checks_running', 'Yak reviewing'],
]);

it('holds the main thread back while Yak fixes the pull request of a sub-thread', function () {
    ['thread' => $thread, 'jane' => $jane, 'review' => $review] = addressScenario();
    addressFinding($review);
    $thread->repositories()->whereNotNull('pull_request_url')->sole()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_reviewed_marks' => ['jane' => $review->commit_sha_reviewed]]);
    $main = Thread::factory()->create(['created_by_user_id' => $jane->id]);
    $thread->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id]);

    $row = rowOf($jane, $main);

    expect($row)->toMatchArray(['viewerState' => 'working', 'stateLine' => 'Fixing review feedback'])
        ->and($row['children'][0]['viewerState'])->toBe('working');
});

it('holds back the ask for your review while Yak fixes its findings', function () {
    ['thread' => $thread, 'jane' => $jane, 'review' => $review] = addressScenario();
    $thread->repositories()->whereNotNull('pull_request_url')->sole()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean']);
    expect(rowOf($jane, $thread)['viewerState'])->toBe('review_for_you');

    $finding = addressFinding($review);
    expect(rowOf($jane, $thread))->toMatchArray(['viewerState' => 'working', 'stateLine' => 'Fixing review feedback']);

    $finding->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);
    expect(rowOf($jane, $thread)['viewerState'])->toBe('review_for_you');
});

it('lets a finished sub-thread run again, and stops its clock, when findings are left open', function () {
    ['thread' => $child, 'jane' => $jane, 'review' => $review] = addressScenario();
    addressFinding($review);
    $child->repositories()->whereNotNull('pull_request_url')->sole()->update(['ci_status' => 'passing', 'review_stopped_for' => 'person']);
    $child->tasks()->update(['status' => TaskStatus::Success]);
    $main = Thread::factory()->create(['created_by_user_id' => $jane->id]);
    $child->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id, 'result_summary' => 'Added the export.']);
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->sole()->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6)]);
    $this->actingAs($jane);

    $row = ThreadBoardData::for($main->fresh(), $jane)['rows'][0];

    expect($row)->toMatchArray(['state' => 'waiting', 'stateText' => 'Review findings open', 'seconds' => 180])
        ->and($row['actions'])->toMatchArray(['canRerun' => true, 'canStop' => false])
        ->and(collect($row['spans'])->where('to', null)->all())->toBe([]);
});

it('waits for the review of new commits once the thread was quiet, and for a deep review on hold', function () {
    ['thread' => $thread, 'jane' => $jane, 'review' => $review] = addressScenario();
    $repository = $thread->repositories()->whereNotNull('pull_request_url')->sole();
    $repository->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_head_sha' => 'def456', 'pull_request_reviewed_marks' => ['jane' => 'def456']]);
    expect(rowOf($jane, $thread)['viewerState'])->toBe('ready_to_merge');

    $this->travel(ReviewLoop::QUIET_MINUTES + 1)->minutes();
    expect(rowOf($jane, $thread))->toMatchArray(['viewerState' => 'checks_running', 'stateLine' => 'Yak reviewing']);

    $review->update(['commit_sha_reviewed' => 'def456']);
    expect(rowOf($jane, $thread)['viewerState'])->toBe('ready_to_merge');

    $review->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Team', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);
    expect(rowOf($jane, $thread))->toMatchArray(['viewerState' => 'checks_running', 'stateLine' => 'Yak reviewing']);
});

it('shows a fix turn that runs in a sub-thread on the row of its main thread', function () {
    ['thread' => $child, 'jane' => $jane, 'review' => $review] = addressScenario();
    addressFinding($review);
    $child->repositories()->whereNotNull('pull_request_url')->sole()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_reviewed_marks' => ['jane' => $review->commit_sha_reviewed]]);
    $main = Thread::factory()->create(['created_by_user_id' => $jane->id]);
    $child->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id]);
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->sole()->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => 'system', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    $row = rowOf($jane, $main);

    expect($row)->toMatchArray(['viewerState' => 'working', 'stateLine' => 'Fixing review feedback'])
        ->and($row['children'][0])->toMatchArray(['viewerState' => 'working', 'state' => 'working']);
});

it('is at work from the start, while the first turn of a new thread is made ready', function (TaskStatus $status) {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => $status, 'dispatched_at' => now()]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'working', 'stateLine' => null]);
})->with([TaskStatus::Pending, TaskStatus::Running]);

it('is the turn of the owner when nothing starts the first turn', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    // GitHub did not find the branch to start on, so no job was sent.
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Pending, 'dispatched_at' => null]);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('your_turn');
});

it('is not the turn of the owner while a sub-thread goes on by itself', function (array $child, ?TaskStatus $task, string $state) {
    $owner = User::factory()->create();
    $main = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $sub = Thread::factory()->child($main)->create(['created_by_user_id' => $owner->id]);

    if ($task !== null) {
        $yakTask = YakTask::factory()->create(['thread_id' => $sub->id, 'status' => $task]);
        TaskRun::factory()->create(['thread_id' => $sub->id, 'yak_task_id' => $yakTask->id, 'turn_state' => $task === TaskStatus::Running ? TurnState::Running : TurnState::Completed]);
    }

    $sub->forceFill($child)->save();

    expect(rowOf($owner, $main))->toMatchArray(['viewerState' => $state, 'stateLine' => null]);

    $sub->forceFill(['status' => ThreadStatus::Closed])->save();

    expect(rowOf($owner, $main)['viewerState'])->toBe('your_turn');
})->with([
    'a turn runs' => [[], TaskStatus::Running, 'working'],
    'it waits for a free place' => [fn () => ['queued_for_slot_at' => now()], null, 'working'],
    'it waits for a sandbox' => [['blocked_reason' => ThreadBlockReason::WaitingForSandbox], null, 'working'],
    'it waits for the repository setup' => [['blocked_reason' => ThreadBlockReason::WaitingForRepository], null, 'working'],
    'it starts' => [fn () => ['start_requested_at' => now()], null, 'working'],
    'its checks run before the pull request opens' => [[], TaskStatus::AwaitingCi, 'checks_running'],
    'it is done' => [['result_summary' => 'Added the export.'], TaskStatus::Success, 'your_turn'],
]);

it('stays the turn of the owner while a card in the family waits for them and a sub-thread works', function (array $main, array $sub, string $settledOn, array $settled) {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id, ...$main]);
    $waiting = Thread::factory()->child($thread)->create(['created_by_user_id' => $owner->id, 'result_summary' => 'Added the export.', ...$sub]);
    $working = Thread::factory()->child($thread)->create(['created_by_user_id' => $owner->id]);
    TaskRun::factory()->create(['thread_id' => $working->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $working->id, 'status' => TaskStatus::Running])->id, 'turn_state' => TurnState::Running]);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('your_turn');

    ($settledOn === 'main' ? $thread : $waiting)->forceFill($settled)->save();

    expect(rowOf($owner, $thread)['viewerState'])->toBe('working');
})->with([
    'the work of a sub-thread waits to be published' => [['visibility' => ThreadVisibility::Private], ['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE], 'main', fn () => ['publish_acknowledged_at' => now()]],
    'the main thread has a decision to make' => [['queue_paused_reason' => QueuePauseReason::Decision], [], 'main', ['queue_paused_reason' => null]],
    'the main thread has a paused queue' => [['queue_paused_reason' => QueuePauseReason::Stopped], [], 'main', ['queue_paused_reason' => null]],
    'a sub-thread has a decision to make' => [[], ['queue_paused_reason' => QueuePauseReason::Decision], 'sub', ['queue_paused_reason' => null]],
]);

it('does not call a queued sub-thread working once something blocks it that waits for a person', function (ThreadBlockReason $reason) {
    [$owner, $teammate] = User::factory()->count(2)->create();
    $main = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    Thread::factory()->child($main)->create(['created_by_user_id' => $owner->id, 'queued_for_slot_at' => now(), 'blocked_reason' => $reason]);

    $seenByTeammate = ThreadList::for($teammate, ThreadListFilter::Everyone)['threads'][0];

    expect($seenByTeammate['children'][0]['viewerState'])->toBe('waiting_on_others')
        ->and($seenByTeammate['viewerState'])->toBe('waiting_on_others')
        ->and(rowOf($owner, $main)['viewerState'])->toBe('needs_you');
})->with([ThreadBlockReason::RepositorySetupFailed, ThreadBlockReason::UsageLimit]);

it('is the turn of the owner again once they stopped a stack that waited for its place', function (ThreadBlockReason $reason) {
    $owner = User::factory()->create();
    $main = Thread::factory()->create(['created_by_user_id' => $owner->id, 'stack_stopped_at' => now()]);
    Thread::factory()->child($main)->create(['created_by_user_id' => $owner->id, 'blocked_reason' => $reason]);

    expect(rowOf($owner, $main)['viewerState'])->toBe('your_turn');
})->with([ThreadBlockReason::WaitingForSandbox, ThreadBlockReason::WaitingForRepository]);

it('does not call a sub-thread ready, in the sidebar or on the board, while Yak still works on its review', function () {
    ['thread' => $child, 'jane' => $jane, 'review' => $review] = addressScenario();
    $repository = $child->repositories()->whereNotNull('pull_request_url')->sole();
    $repository->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean']);
    $child->tasks()->update(['status' => TaskStatus::Success]);
    $main = Thread::factory()->create(['created_by_user_id' => $jane->id]);
    $child->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id, 'result_summary' => 'Added the export.']);
    $states = function () use ($jane, $main): array {
        $board = ThreadBoardData::for($main->fresh(), $jane);
        $listed = rowOf($jane, $main)['children'][0];

        return [[$listed['state'], $listed['stateText']], [$board['rows'][0]['state'], $board['rows'][0]['stateText']], $board['readyCount']];
    };

    expect($states())->toBe([['ready', 'Ready to merge'], ['ready', 'Ready to merge'], 1]);

    $finding = addressFinding($review);

    expect($states())->toBe([['checks', 'Fixing review feedback'], ['checks', 'Fixing review feedback'], 0]);

    $repository->update(['review_stopped_for' => 'person']);

    expect($states())->toBe([['waiting', 'Review findings open'], ['waiting', 'Review findings open'], 0]);

    $finding->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);
    $repository->update(['review_stopped_for' => null, 'review_fix_run_id' => 1]);

    expect($states())->toBe([['checks', 'Yak reviewing'], ['checks', 'Yak reviewing'], 0]);
});

it('is the turn of the owner when Yak stopped and left findings open, until they are settled', function (string $stop) {
    ['thread' => $thread, 'jane' => $jane, 'review' => $review] = addressScenario();
    $finding = addressFinding($review);
    $thread->repositories()->whereNotNull('pull_request_url')->sole()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_reviewed_marks' => ['jane' => $review->commit_sha_reviewed], 'review_stopped_for' => $stop, 'review_rounds' => ReviewLoop::MAX_ROUNDS]);

    expect(rowOf($jane, $thread))->toMatchArray(['viewerState' => 'your_turn', 'stateLine' => 'Review findings open']);

    $finding->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);

    expect(rowOf($jane, $thread)['viewerState'])->toBe('ready_to_merge');
})->with(['person', 'rounds', 'usage_limit']);

it('no longer waits for the walkthrough video before it asks for review', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/walkthrough']);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'script', 'type' => 'file', 'created_at' => now()->subMinutes(5)]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'review_for_you', 'stateLine' => 'Checks passed · your review']);
});

it('lists a teammate\'s thread that requests the viewer\'s review on Mine', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $reviewer = User::factory()->create(['github_login' => 'ana']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread, ['pull_request_requested_reviewers' => ['ana']]);

    expect(rowOf($reviewer, $thread))->toMatchArray(['viewerState' => 'review_for_you', 'stateLine' => 'Review requested'])
        ->and(rowOf($owner, $thread)['viewerState'])->toBe('review_for_you');
});

it('waits for the teammate the owner asked, also when GitHub would let the pull request merge', function () {
    $owner = User::factory()->create(['github_login' => 'Alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $repository = openPullRequest($thread, ['pull_request_reviewed_marks' => ['alex' => 'abc123'], 'pull_request_requested_reviewers' => ['alex', 'ana']]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'waiting_on_others', 'stateLine' => 'Review by ana']);

    $repository->update(['pull_request_requested_reviewers' => ['alex']]);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('ready_to_merge');
});

it('shows another person\'s thread as waiting on them', function () {
    $owner = User::factory()->create(['name' => 'Sam Lee']);
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);

    $row = collect(ThreadList::for($viewer, ThreadListFilter::Everyone)['threads'])->firstWhere('id', $thread->public_id);

    expect($row)->toMatchArray(['viewerState' => 'waiting_on_others', 'stateLine' => 'Waiting on Sam Lee']);
});

it('names who claimed a thread that nobody started, but never tells them that a sub-thread waits on them', function () {
    $owner = User::factory()->create(['name' => 'Sam Lee']);
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => null, 'owner_user_id' => $owner->id]);
    Thread::factory()->child($thread)->create(['created_by_user_id' => null]);

    $row = collect(ThreadList::for($viewer, ThreadListFilter::Everyone)['threads'])->firstWhere('id', $thread->public_id);

    expect($row['stateLine'])->toBe('Waiting on Sam Lee')
        ->and(rowOf($owner, $thread)['children'][0]['stateLine'])->toBeNull();
});

it('fades a quiet thread after the viewer\'s dust setting', function () {
    $owner = User::factory()->create(['dust_after_days' => 3]);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'last_activity_at' => now()->subDays(5)]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'your_turn', 'isDusty' => true, 'idleDays' => 5]);

    $thread->update(['last_pull_request_event_at' => now()->subDay()]);

    expect(rowOf($owner, $thread))->toMatchArray(['isDusty' => false, 'idleDays' => 1]);
});

it('keeps a merged thread in the Merged group for a day', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'status' => ThreadStatus::Closed, 'closed_at' => now()->subHours(2), 'close_reason' => 'pr_merged']);
    openPullRequest($thread, ['pull_request_state' => 'merged']);
    $old = Thread::factory()->create(['created_by_user_id' => $owner->id, 'status' => ThreadStatus::Closed, 'closed_at' => now()->subDays(2), 'close_reason' => 'pr_merged']);

    $merged = ThreadList::for($owner, withSidebarExtras: true)['merged'];

    expect(array_column($merged, 'id'))->toBe([$thread->public_id])
        ->and($merged[0])->toMatchArray(['viewerState' => 'merged', 'stateLine' => 'Merged'])
        ->and($old->public_id)->not->toBeIn(array_column($merged, 'id'));
});

/** A turn that ended, in the first task of the thread. */
function finishedTurn(Thread $thread, DateTimeInterface $finishedAt): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Success]);

    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => $finishedAt]);
}

it('calls an open thread merged once its pull requests are and the viewer has nothing left in it', function (Closure $arrange) {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subHours(2), 'last_pushed_sha' => 'abc123']);
    $arrange($thread, $owner);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'merged', 'stateLine' => 'Merged', 'needsYouReason' => null]);
})->with([
    'no reply since' => [fn () => null],
    'the last reply came before the merge and was never opened' => [fn (Thread $thread) => finishedTurn($thread, now()->subHours(3))],
    'the reply after the merge was read' => [function (Thread $thread, User $owner): void {
        finishedTurn($thread, now()->subHour());
        ThreadView::query()->create(['thread_id' => $thread->id, 'user_id' => $owner->id, 'last_seen_at' => now()]);
    }],
    'a repository that is only read' => [fn (Thread $thread) => ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'last_pushed_sha' => 'def456'])],
    'the last reply of a sub-thread came before the merge' => [fn (Thread $thread, User $owner) => finishedTurn(Thread::factory()->child($thread)->create(['created_by_user_id' => $owner->id]), now()->subHours(3))],
    'a sub-thread that a teammate asked for is idle' => [fn (Thread $thread) => finishedTurn(Thread::factory()->child($thread)->create(['created_by_user_id' => User::factory()->create()->id]), now()->subHours(3))],
    'the snooze ended and the thread was opened since' => [function (Thread $thread, User $owner): void {
        ThreadSnooze::factory()->create(['user_id' => $owner->id, 'thread_id' => $thread->id, 'snoozed_until' => now()->subHour()]);
        ThreadView::query()->create(['thread_id' => $thread->id, 'user_id' => $owner->id, 'last_seen_at' => now()]);
    }],
]);

it('keeps an open thread out of Merged while something is left in it', function (Closure $leave, ?string $line) {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subHours(2)]);
    $leave($thread);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'your_turn', 'stateLine' => $line]);
})->with([
    'work that Yak named' => [fn (Thread $thread) => $thread->update(['remaining_work' => 'the settings page']), 'Still to do: the settings page'],
    'a push without a pull request' => [fn (Thread $thread) => ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'last_pushed_sha' => 'def456']), null],
    'commits that are not pushed' => [fn (Thread $thread) => $thread->update(['unpushed_commits_error' => 'GitHub refused the push.']), 'Not on GitHub yet'],
    'a turn that Yak paused, also once it was read' => [function (Thread $thread): void {
        finishedTurn($thread, now()->subHour())->update(['turn_state' => TurnState::StoppedByGuard]);
        ThreadView::query()->create(['thread_id' => $thread->id, 'user_id' => $thread->created_by_user_id, 'last_seen_at' => now()]);
    }, 'Paused after a long run'],
    'a reply after the merge that nobody read' => [fn (Thread $thread) => finishedTurn($thread, now()->subHour()), null],
    'a reply of a sub-thread after the merge that nobody read' => [fn (Thread $thread) => finishedTurn(Thread::factory()->child($thread)->create(['created_by_user_id' => $thread->created_by_user_id]), now()->subHour()), null],
    'a sub-thread that Yak paused, also once it was read' => [function (Thread $thread): void {
        $child = Thread::factory()->child($thread)->create(['created_by_user_id' => $thread->created_by_user_id]);
        finishedTurn($child, now()->subHour())->update(['turn_state' => TurnState::StoppedByGuard]);
        ThreadView::query()->create(['thread_id' => $child->id, 'user_id' => $thread->created_by_user_id, 'last_seen_at' => now()]);
    }, null],
    'a sub-thread that failed' => [fn (Thread $thread) => YakTask::factory()->create(['thread_id' => Thread::factory()->child($thread)->create(['created_by_user_id' => $thread->created_by_user_id])->id, 'status' => TaskStatus::Failed]), null],
    'a sub-thread on the computer of the owner' => [fn (Thread $thread) => Thread::factory()->child($thread)->ownedByDevice(Device::factory()->create(['user_id' => $thread->created_by_user_id])->id)->create(['created_by_user_id' => $thread->created_by_user_id]), null],
    'a snooze that ended and that nobody noticed' => [fn (Thread $thread) => ThreadSnooze::factory()->create(['user_id' => $thread->created_by_user_id, 'thread_id' => $thread->id, 'snoozed_until' => now()->subHour()]), 'Back from snooze'],
    'a sub-thread with a push without a pull request' => [function (Thread $thread): void {
        $child = Thread::factory()->create(['parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id, 'created_by_user_id' => $thread->created_by_user_id]);
        ThreadRepository::factory()->create(['thread_id' => $child->id, 'last_pushed_sha' => 'def456']);
    }, null],
]);

it('counts only the sub-threads that ask somebody else something as waiting, once the thread is merged', function () {
    [$owner, $teammate] = User::factory()->count(2)->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subHours(2)]);
    Thread::factory()->child($thread)->create(['created_by_user_id' => $teammate->id]);
    Thread::factory()->child($thread)->create(['created_by_user_id' => $teammate->id, 'open_questions' => [['id' => 'form', 'userId' => $teammate->id, 'runId' => null, 'questions' => [['text' => 'Which form?']]]]]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'waiting_on_others', 'stateLine' => '1 of 2 sub-threads · waiting on others']);
});

it('tells a teammate that a merged thread waits on its owner while something in it failed or is blocked', function (Closure $stop) {
    $owner = User::factory()->create(['name' => 'Sam Lee']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subHours(2)]);
    $stop($thread);

    expect(rowOf($owner, $thread)['viewerState'])->toBe('needs_you')
        ->and(ThreadList::rowFor(User::factory()->create(), $thread))->toMatchArray(['viewerState' => 'waiting_on_others', 'stateLine' => 'Waiting on Sam Lee']);
})->with([
    'its last request failed' => [fn (Thread $thread) => finishedTurn($thread, now()->subHour())->update(['turn_state' => TurnState::Failed])],
    'it is blocked' => [fn (Thread $thread) => $thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit])],
    'a sub-thread failed' => [fn (Thread $thread) => YakTask::factory()->create(['thread_id' => Thread::factory()->child($thread)->create(['created_by_user_id' => $thread->created_by_user_id, 'failure_retries' => 2])->id, 'status' => TaskStatus::Failed])],
]);

it('sends the viewer\'s grouping and collapsed groups with the list', function () {
    $owner = User::factory()->create(['thread_list_grouping' => 'date', 'thread_list_collapsed' => ['state:merged']]);

    expect(ThreadList::for($owner))->toMatchArray(['grouping' => 'date', 'collapsedGroups' => ['state:merged']]);
});

it('keeps the badge count and Mine membership for a review request on every tab and search', function () {
    $owner = User::factory()->create(['github_login' => 'Alex']);
    $reviewer = User::factory()->create(['github_login' => 'Ana']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'title' => 'Retry webhooks']);
    openPullRequest($thread, ['pull_request_requested_reviewers' => ['ana']]);

    expect(ThreadList::isMine($reviewer, $thread))->toBeTrue()
        ->and(ThreadList::for($reviewer)['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Closed)['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Mine, 'nothing matches this')['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Everyone)['attentionCount'])->toBe(1);
});

it('builds the merged list and unthreaded pull requests only for the sidebar', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);

    expect(ThreadList::for($owner))->not->toHaveKeys(['merged', 'unthreadedPullRequests'])
        ->and(ThreadList::for($owner, withSidebarExtras: true))->toHaveKeys(['merged', 'unthreadedPullRequests']);
});

it('says how the last turn ended when it did not finish', function (TurnState $turnState, string $line) {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    finishedTurn($thread, now()->subHour())->update(['turn_state' => $turnState]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'your_turn', 'stateLine' => $line]);
})->with([
    'a person stopped it' => [TurnState::Interrupted, 'Stopped'],
    'it ran too long' => [TurnState::StoppedByGuard, 'Paused after a long run'],
]);

it('shows a recording whose checks still failed as failed, and a recording that hit an error as quiet', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Success]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'last_result_event' => ['is_error' => false, 'result' => 'Done']]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'text' => 'Record a walkthrough', 'intent' => 'record_walkthrough', 'source' => 'system']);

    $stoppedIds = fn () => ThreadRequestStatus::scope(Thread::query()->withoutGlobalScopes(), ['stopped'])->pluck('id')->all();
    $run->update(['last_result_event' => ['is_error' => true, 'result' => 'Overloaded']]);

    expect(rowOf($owner, $thread)['isFailed'])->toBeFalse()
        ->and($stoppedIds())->not->toContain($thread->id)
        ->and(ThreadRequestStatus::for($thread)['key'])->not->toBe('stopped');

    $run->update(['last_result_event' => ['is_error' => true, 'walkthrough_checks_failed' => true, 'result' => 'Visual capture: failed']]);

    expect(rowOf($owner, $thread))->toMatchArray(['isFailed' => true, 'needsYouLabel' => 'Failed', 'needsYouDetail' => 'Walkthrough checks still fail'])
        ->and($stoppedIds())->toContain($thread->id)
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('stopped');
});

it('reads Working with the label Recording walkthrough while a recording turn runs', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    openPullRequest($thread);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Success]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'text' => 'Record a walkthrough', 'intent' => 'record_walkthrough', 'author_user_id' => $owner->id]);

    expect(rowOf($owner, $thread))->toMatchArray(['viewerState' => 'working', 'stateLine' => 'Recording walkthrough']);
});

it('lists a teleported thread under Teleported for the person whose computer has it', function () {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $sam = User::factory()->create();
    $device = Device::factory()->create(['user_id' => $jane->id, 'name' => 'Work Mac']);
    $thread = Thread::factory()->ownedByDevice($device->id)->create(['created_by_user_id' => $jane->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $sam->id, 'turn_state' => TurnState::Completed]);

    expect(rowOf($jane, $thread))->toMatchArray(['viewerState' => 'teleported', 'stateLine' => 'On Work Mac'])
        // A teammate does not read the name of the computer.
        ->and(rowOf($sam, $thread))->toMatchArray(['viewerState' => 'waiting_on_others', 'stateLine' => 'On Jane’s computer']);
});

it('does not ask about what stopped Yak while a computer has the thread', function () {
    $jane = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $jane->id, 'blocked_reason' => ThreadBlockReason::AccountInvalid]);

    expect(rowOf($jane, $thread)['viewerState'])->toBe('needs_you');

    $thread->update(['owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => Device::factory()->create(['user_id' => $jane->id])->id]);

    expect(rowOf($jane, $thread))->toMatchArray(['viewerState' => 'teleported', 'needsYouReason' => null]);
});
