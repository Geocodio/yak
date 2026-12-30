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
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

/** The rows of one build of the viewer's list, by thread id. */
function viewerRows(User $viewer, ThreadListFilter $filter = ThreadListFilter::Mine): array
{
    $list = ThreadList::for($viewer, $filter);

    return collect([...$list['starred'], ...$list['needsYou'], ...$list['threads']])->keyBy('id')->all();
}

/** `[viewerState, stateLine]` of the threads, under the names the threads have here. */
function viewerStatesOf(array $rows, array $threads): array
{
    return array_map(fn (Thread $thread): array => [$rows[$thread->public_id]['viewerState'], $rows[$thread->public_id]['stateLine']], $threads);
}

/** A green pull request of its own repository, so that no two threads share a review. */
function greenPullRequest(Thread $thread, array $overrides = []): ThreadRepository
{
    $repo = "acme/green-{$thread->id}";

    return ThreadRepository::factory()->for($thread)->withPullRequest($thread->id)->create([
        'repo' => $repo,
        'pull_request_url' => "https://github.com/{$repo}/pull/{$thread->id}",
        'pull_request_head_sha' => 'abc123',
        'pull_request_mergeable_state' => 'clean',
        'ci_status' => 'passing',
        ...$overrides,
    ]);
}

/** A turn that ended, in a task of its own. */
function turnThatEnded(Thread $thread, int $hoursAgo, TurnState $state = TurnState::Completed): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Success]);

    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state, 'finished_at' => now()->subHours($hoursAgo)]);
}

function liveTurnOn(Thread $thread): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Running]);

    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
}

function walkthroughPrompt(TaskRun $run, array $attributes): void
{
    ThreadTurnMessage::query()->create([...$attributes, 'task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'text' => 'Record a walkthrough']);
}

/**
 * One more thread of Jane's with a green, mergeable pull request that Yak reviewed once. Call `addressScenario()` first.
 *
 * @return array{0: Thread, 1: ThreadRepository, 2: PrReview}
 */
function reviewedThread(User $jane, int $number, array $repository = []): array
{
    $thread = Thread::factory()->create(['created_by_user_id' => $jane->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pr_url' => "https://github.com/acme/app/pull/{$number}", 'status' => TaskStatus::Success]);
    $pullRequest = addressPullRequest($thread, $number);
    $pullRequest->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', ...$repository]);

    return [$thread, $pullRequest, addressReview($number)];
}

it('asks the owner for a review of a green pull request until they marked its head, or Yak reviews it', function () {
    $owner = User::factory()->create(['github_login' => 'Alex']);
    $mine = fn (): Thread => Thread::factory()->create(['created_by_user_id' => $owner->id]);
    [$fresh, $marked, $pushedSince, $inReview, $recorded, $asked, $onlyMe] = [$mine(), $mine(), $mine(), $mine(), $mine(), $mine(), $mine()];
    greenPullRequest($fresh);
    greenPullRequest($marked, ['pull_request_reviewed_marks' => ['alex' => 'abc123']]);
    greenPullRequest($pushedSince, ['pull_request_reviewed_marks' => ['alex' => 'abc123'], 'pull_request_head_sha' => 'def456']);
    $reviewed = greenPullRequest($inReview);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Running, 'pr_url' => $reviewed->pull_request_url, 'context' => json_encode(['head_sha' => 'abc123'])]);
    greenPullRequest($recorded);
    $task = YakTask::factory()->create(['thread_id' => $recorded->id, 'branch_name' => 'yak/walkthrough']);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'script', 'type' => 'file', 'created_at' => now()->subMinutes(5)]);
    greenPullRequest($asked, ['pull_request_reviewed_marks' => ['alex' => 'abc123'], 'pull_request_requested_reviewers' => ['alex', 'ana']]);
    greenPullRequest($onlyMe, ['pull_request_reviewed_marks' => ['alex' => 'abc123'], 'pull_request_requested_reviewers' => ['alex']]);

    expect(viewerStatesOf(viewerRows($owner), compact('fresh', 'marked', 'pushedSince', 'inReview', 'recorded', 'asked', 'onlyMe')))->toBe([
        'fresh' => ['review_for_you', 'Checks passed · your review'],
        'marked' => ['ready_to_merge', 'You approved'],
        'pushedSince' => ['review_for_you', 'Checks passed · your review'],
        'inReview' => ['checks_running', 'Yak reviewing'],
        'recorded' => ['review_for_you', 'Checks passed · your review'],
        'asked' => ['waiting_on_others', 'Review by ana'],
        'onlyMe' => ['ready_to_merge', 'You approved'],
    ]);
});

it('puts a requested review on the reviewer\'s Mine and counts it in the badge on every tab and search', function () {
    $owner = User::factory()->create(['github_login' => 'Alex']);
    $reviewer = User::factory()->create(['github_login' => 'Ana']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'title' => 'Retry webhooks']);
    greenPullRequest($thread, ['pull_request_requested_reviewers' => ['ana']]);

    expect(viewerStatesOf(viewerRows($reviewer), compact('thread')))->toBe(['thread' => ['review_for_you', 'Review requested']])
        ->and(viewerRows($owner)[$thread->public_id]['viewerState'])->toBe('review_for_you')
        ->and(ThreadList::isMine($reviewer, $thread))->toBeTrue()
        ->and(ThreadList::for($reviewer)['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Closed)['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Mine, 'nothing matches this')['attentionCount'])->toBe(1)
        ->and(ThreadList::for($reviewer, ThreadListFilter::Everyone)['attentionCount'])->toBe(1);
});

it('keeps a pull request back while Yak works on its review findings, and hands it over when Yak stopped', function () {
    ['jane' => $jane] = addressScenario();
    $head = ['jane' => 'a41c9e2000000000000000000000000000000000'];
    $threads = [];

    [$threads['clean']] = reviewedThread($jane, 301, ['pull_request_reviewed_marks' => $head]);
    [$threads['findings'], , $review] = reviewedThread($jane, 302, ['pull_request_reviewed_marks' => $head]);
    addressFinding($review);
    [$threads['unmarkedFindings'], , $review] = reviewedThread($jane, 303);
    addressFinding($review);
    [$threads['dismissed'], , $review] = reviewedThread($jane, 304);
    addressFinding($review, attributes: ['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);
    [$threads['finishing']] = reviewedThread($jane, 305, ['pull_request_reviewed_marks' => $head, 'review_fix_run_id' => 1]);

    foreach (['person', 'rounds', 'usage_limit'] as $index => $stop) {
        [$threads[$stop], , $review] = reviewedThread($jane, 310 + $index, ['pull_request_reviewed_marks' => $head, 'review_stopped_for' => $stop, 'review_rounds' => ReviewLoop::MAX_ROUNDS]);
        addressFinding($review);
    }

    [$main] = [$threads['mainOfSub'] = Thread::factory()->create(['created_by_user_id' => $jane->id])];
    [$sub, , $review] = reviewedThread($jane, 320, ['pull_request_reviewed_marks' => $head]);
    addressFinding($review);
    $sub->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id]);

    $turnMain = $threads['mainOfTurn'] = Thread::factory()->create(['created_by_user_id' => $jane->id]);
    [$turnSub, , $review] = reviewedThread($jane, 321, ['pull_request_reviewed_marks' => $head]);
    addressFinding($review);
    $turnSub->update(['parent_thread_id' => $turnMain->id, 'root_thread_id' => $turnMain->id]);
    $run = TaskRun::factory()->create(['thread_id' => $turnSub->id, 'yak_task_id' => $turnSub->tasks()->sole()->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => 'system', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    $rows = viewerRows($jane);

    expect(viewerStatesOf($rows, $threads))->toBe([
        'clean' => ['ready_to_merge', 'You approved'],
        'findings' => ['working', 'Fixing review feedback'],
        'unmarkedFindings' => ['working', 'Fixing review feedback'],
        'dismissed' => ['review_for_you', 'Checks passed · your review'],
        'finishing' => ['checks_running', 'Yak reviewing'],
        'person' => ['your_turn', 'Review findings open'],
        'rounds' => ['your_turn', 'Review findings open'],
        'usage_limit' => ['your_turn', 'Review findings open'],
        'mainOfSub' => ['working', 'Fixing review feedback'],
        'mainOfTurn' => ['working', 'Fixing review feedback'],
    ])
        ->and($rows[$main->public_id]['children'][0]['viewerState'])->toBe('working')
        ->and($rows[$turnMain->public_id]['children'][0])->toMatchArray(['viewerState' => 'working', 'state' => 'working']);
});

it('waits for the review of new commits once the thread was quiet, and for a deep review on hold', function () {
    ['jane' => $jane] = addressScenario();
    [$thread, , $review] = reviewedThread($jane, 301, ['pull_request_head_sha' => 'def456', 'pull_request_reviewed_marks' => ['jane' => 'def456']]);
    $row = fn (): array => viewerStatesOf(viewerRows($jane), ['thread' => $thread])['thread'];

    expect($row())->toBe(['ready_to_merge', 'You approved']);

    $this->travel(ReviewLoop::QUIET_MINUTES + 1)->minutes();

    expect($row())->toBe(['checks_running', 'Yak reviewing']);

    $review->update(['commit_sha_reviewed' => 'def456']);

    expect($row())->toBe(['ready_to_merge', 'You approved']);

    $review->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Team', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);

    expect($row())->toBe(['checks_running', 'Yak reviewing']);
});

it('says the same about a sub-thread in the list and on the board while its review goes on', function () {
    ['thread' => $child, 'jane' => $jane, 'review' => $review] = addressScenario();
    $repository = $child->repositories()->whereNotNull('pull_request_url')->sole();
    $repository->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean']);
    $child->tasks()->update(['status' => TaskStatus::Success]);
    $main = Thread::factory()->create(['created_by_user_id' => $jane->id]);
    $child->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id, 'result_summary' => 'Added the export.']);
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->sole()->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6)]);
    $this->actingAs($jane);
    $states = function () use ($jane, $main): array {
        $board = ThreadBoardData::for($main->fresh(), $jane);
        $listed = viewerRows($jane)[$main->public_id]['children'][0];

        return [[$listed['state'], $listed['stateText']], [$board['rows'][0]['state'], $board['rows'][0]['stateText']], $board['readyCount']];
    };

    expect($states())->toBe([['ready', 'Ready to merge'], ['ready', 'Ready to merge'], 1]);

    $finding = addressFinding($review);

    expect($states())->toBe([['checks', 'Fixing review feedback'], ['checks', 'Fixing review feedback'], 0]);

    $repository->update(['review_stopped_for' => 'person']);
    $row = ThreadBoardData::for($main->fresh(), $jane)['rows'][0];

    expect($states())->toBe([['waiting', 'Review findings open'], ['waiting', 'Review findings open'], 0])
        ->and($row['seconds'])->toBe(180)
        ->and($row['actions'])->toMatchArray(['canRerun' => true, 'canStop' => false])
        ->and(collect($row['spans'])->where('to', null)->all())->toBe([]);

    $finding->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);
    $repository->update(['review_stopped_for' => null, 'review_fix_run_id' => 1]);

    expect($states())->toBe([['checks', 'Yak reviewing'], ['checks', 'Yak reviewing'], 0]);
});

it('is at work while the first turn or a sub-thread goes on by itself, and the owner\'s turn after', function () {
    $owner = User::factory()->create();
    $mine = fn (array $attributes = []): Thread => Thread::factory()->create(['created_by_user_id' => $owner->id, ...$attributes]);
    $threads = [];

    foreach (['pending' => [TaskStatus::Pending, now()], 'running' => [TaskStatus::Running, now()], 'notStarted' => [TaskStatus::Pending, null]] as $name => [$status, $dispatchedAt]) {
        $threads[$name] = $mine();
        YakTask::factory()->create(['thread_id' => $threads[$name]->id, 'status' => $status, 'dispatched_at' => $dispatchedAt]);
    }

    $subs = [
        'subTurnRuns' => [[], TaskStatus::Running],
        'subWaitsForPlace' => [['queued_for_slot_at' => now()], null],
        'subWaitsForSandbox' => [['blocked_reason' => ThreadBlockReason::WaitingForSandbox], null],
        'subWaitsForSetup' => [['blocked_reason' => ThreadBlockReason::WaitingForRepository], null],
        'subStarts' => [['start_requested_at' => now()], null],
        'subInCi' => [[], TaskStatus::AwaitingCi],
        'subDone' => [['result_summary' => 'Added the export.'], TaskStatus::Success],
        'subClosed' => [['status' => ThreadStatus::Closed], TaskStatus::Running],
    ];

    foreach ($subs as $name => [$attributes, $status]) {
        $threads[$name] = $mine();
        $sub = Thread::factory()->child($threads[$name])->create(['created_by_user_id' => $owner->id]);

        if ($status === TaskStatus::Running) {
            liveTurnOn($sub);
        } elseif ($status !== null) {
            $task = YakTask::factory()->create(['thread_id' => $sub->id, 'status' => $status]);
            TaskRun::factory()->create(['thread_id' => $sub->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
        }

        $sub->forceFill($attributes)->save();
    }

    foreach (['stoppedStackSandbox' => ThreadBlockReason::WaitingForSandbox, 'stoppedStackSetup' => ThreadBlockReason::WaitingForRepository] as $name => $reason) {
        $threads[$name] = $mine(['stack_stopped_at' => now()]);
        Thread::factory()->child($threads[$name])->create(['created_by_user_id' => $owner->id, 'blocked_reason' => $reason]);
    }

    expect(array_map(fn (array $state): string => $state[0], viewerStatesOf(viewerRows($owner), $threads)))->toBe([
        'pending' => 'working',
        'running' => 'working',
        'notStarted' => 'your_turn',
        'subTurnRuns' => 'working',
        'subWaitsForPlace' => 'working',
        'subWaitsForSandbox' => 'working',
        'subWaitsForSetup' => 'working',
        'subStarts' => 'working',
        'subInCi' => 'checks_running',
        'subDone' => 'your_turn',
        'subClosed' => 'your_turn',
        'stoppedStackSandbox' => 'your_turn',
        'stoppedStackSetup' => 'your_turn',
    ]);
});

it('stays the owner\'s turn while a card in the family waits for them and a sub-thread works', function () {
    $owner = User::factory()->create();
    $threads = [];
    $settle = [];
    $cases = [
        'publish' => [['visibility' => ThreadVisibility::Private], ['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE], 'main', ['publish_acknowledged_at' => now()]],
        'mainDecision' => [['queue_paused_reason' => QueuePauseReason::Decision], [], 'main', ['queue_paused_reason' => null]],
        'mainQueue' => [['queue_paused_reason' => QueuePauseReason::Stopped], [], 'main', ['queue_paused_reason' => null]],
        'subDecision' => [[], ['queue_paused_reason' => QueuePauseReason::Decision], 'sub', ['queue_paused_reason' => null]],
    ];

    foreach ($cases as $name => [$main, $sub, $settledOn, $settled]) {
        $threads[$name] = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id, ...$main]);
        $waiting = Thread::factory()->child($threads[$name])->create(['created_by_user_id' => $owner->id, 'result_summary' => 'Added the export.', ...$sub]);
        liveTurnOn(Thread::factory()->child($threads[$name])->create(['created_by_user_id' => $owner->id]));
        $settle[] = [$settledOn === 'main' ? $threads[$name] : $waiting, $settled];
    }

    $states = fn (): array => array_map(fn (array $state): string => $state[0], viewerStatesOf(viewerRows($owner), $threads));

    expect($states())->toBe(array_fill_keys(array_keys($cases), 'your_turn'));

    foreach ($settle as [$thread, $attributes]) {
        $thread->forceFill($attributes)->save();
    }

    expect($states())->toBe(array_fill_keys(array_keys($cases), 'working'));
});

it('asks the owner, not a teammate, about a queued sub-thread that waits for a person', function (ThreadBlockReason $reason) {
    [$owner, $teammate] = User::factory()->count(2)->create();
    $main = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    Thread::factory()->child($main)->create(['created_by_user_id' => $owner->id, 'queued_for_slot_at' => now(), 'blocked_reason' => $reason]);

    $seenByTeammate = viewerRows($teammate, ThreadListFilter::Everyone)[$main->public_id];

    expect($seenByTeammate['children'][0]['viewerState'])->toBe('waiting_on_others')
        ->and($seenByTeammate['viewerState'])->toBe('waiting_on_others')
        ->and(viewerRows($owner)[$main->public_id]['viewerState'])->toBe('needs_you');
})->with([ThreadBlockReason::RepositorySetupFailed, ThreadBlockReason::UsageLimit]);

it('names whom another person\'s thread waits on, but never on a sub-thread of your own', function () {
    $owner = User::factory()->create(['name' => 'Sam Lee']);
    $viewer = User::factory()->create();
    $started = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $claimed = Thread::factory()->create(['created_by_user_id' => null, 'owner_user_id' => $owner->id]);
    Thread::factory()->child($claimed)->create(['created_by_user_id' => null]);

    expect(viewerStatesOf(viewerRows($viewer, ThreadListFilter::Everyone), compact('started', 'claimed')))->toBe([
        'started' => ['waiting_on_others', 'Waiting on Sam Lee'],
        'claimed' => ['waiting_on_others', 'Waiting on Sam Lee'],
    ])->and(viewerRows($owner)[$claimed->public_id]['children'][0]['stateLine'])->toBeNull();
});

it('fades a quiet thread after the viewer\'s dust setting', function () {
    $owner = User::factory()->create(['dust_after_days' => 3]);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'last_activity_at' => now()->subDays(5)]);

    expect(viewerRows($owner)[$thread->public_id])->toMatchArray(['viewerState' => 'your_turn', 'isDusty' => true, 'idleDays' => 5]);

    $thread->update(['last_pull_request_event_at' => now()->subDay()]);

    expect(viewerRows($owner)[$thread->public_id])->toMatchArray(['isDusty' => false, 'idleDays' => 1]);
});

it('keeps a merged thread in the sidebar\'s Merged group for a day', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $closed = ['created_by_user_id' => $owner->id, 'status' => ThreadStatus::Closed, 'close_reason' => 'pr_merged'];
    $thread = Thread::factory()->create([...$closed, 'closed_at' => now()->subHours(2)]);
    greenPullRequest($thread, ['pull_request_state' => 'merged']);
    Thread::factory()->create([...$closed, 'closed_at' => now()->subDays(2)]);

    $list = ThreadList::for($owner, withSidebarExtras: true);

    expect(array_column($list['merged'], 'id'))->toBe([$thread->public_id])
        ->and($list['merged'][0])->toMatchArray(['viewerState' => 'merged', 'stateLine' => 'Merged'])
        ->and($list)->toHaveKey('unthreadedPullRequests')
        ->and(array_values(array_intersect(array_keys(ThreadList::for($owner)), ['merged', 'unthreadedPullRequests'])))->toBe([]);
});

/** A thread of the owner whose pull request was merged two hours ago. */
function mergedThreadOf(User $owner): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    greenPullRequest($thread, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subHours(2), 'last_pushed_sha' => 'abc123']);

    return $thread;
}

function subOf(Thread $thread, ?int $createdBy = null): Thread
{
    return Thread::factory()->child($thread)->create(['created_by_user_id' => $createdBy ?? $thread->created_by_user_id]);
}

function seenNow(Thread $thread, User $viewer): void
{
    ThreadView::query()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id, 'last_seen_at' => now()]);
}

it('calls an open thread merged once its pull request is and the viewer has nothing left in it', function () {
    $owner = User::factory()->create();
    $teammate = User::factory()->create();
    $cases = [
        'noReply' => fn () => null,
        'replyBeforeMerge' => fn (Thread $thread) => turnThatEnded($thread, 3),
        'replyAfterMergeRead' => function (Thread $thread) use ($owner): void {
            turnThatEnded($thread, 1);
            seenNow($thread, $owner);
        },
        'readOnlyRepository' => fn (Thread $thread) => ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'last_pushed_sha' => 'def456']),
        'subReplyBeforeMerge' => fn (Thread $thread) => turnThatEnded(subOf($thread), 3),
        'idleSubOfTeammate' => fn (Thread $thread) => turnThatEnded(subOf($thread, $teammate->id), 3),
        'snoozeEndedAndOpened' => function (Thread $thread) use ($owner): void {
            ThreadSnooze::factory()->create(['user_id' => $owner->id, 'thread_id' => $thread->id, 'snoozed_until' => now()->subHour()]);
            seenNow($thread, $owner);
        },
    ];
    $threads = array_map(function (Closure $arrange) use ($owner): Thread {
        $arrange($thread = mergedThreadOf($owner));

        return $thread;
    }, $cases);

    $rows = viewerRows($owner);

    expect(viewerStatesOf($rows, $threads))->toBe(array_fill_keys(array_keys($cases), ['merged', 'Merged']))
        ->and(array_column($rows, 'needsYouReason'))->toBe(array_fill(0, count($cases), null));
});

it('keeps an open thread out of Merged while something is left in it', function () {
    $owner = User::factory()->create();
    $cases = [
        'namedWork' => [fn (Thread $thread) => $thread->update(['remaining_work' => 'the settings page']), 'Still to do: the settings page'],
        'pushWithoutPullRequest' => [fn (Thread $thread) => ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'last_pushed_sha' => 'def456']), null],
        'unpushedCommits' => [fn (Thread $thread) => $thread->update(['unpushed_commits_error' => 'GitHub refused the push.']), 'Not on GitHub yet'],
        'pausedTurnRead' => [function (Thread $thread) use ($owner): void {
            turnThatEnded($thread, 1, TurnState::StoppedByGuard);
            seenNow($thread, $owner);
        }, 'Paused after a long run'],
        'unreadReply' => [fn (Thread $thread) => turnThatEnded($thread, 1), null],
        'unreadSubReply' => [fn (Thread $thread) => turnThatEnded(subOf($thread), 1), null],
        'pausedSubRead' => [function (Thread $thread) use ($owner): void {
            turnThatEnded($child = subOf($thread), 1, TurnState::StoppedByGuard);
            seenNow($child, $owner);
        }, null],
        'failedSub' => [fn (Thread $thread) => YakTask::factory()->create(['thread_id' => subOf($thread)->id, 'status' => TaskStatus::Failed]), null],
        'subOnComputer' => [fn (Thread $thread) => Thread::factory()->child($thread)->ownedByDevice(Device::factory()->create(['user_id' => $owner->id])->id)->create(['created_by_user_id' => $owner->id]), null],
        'snoozeEndedUnnoticed' => [fn (Thread $thread) => ThreadSnooze::factory()->create(['user_id' => $owner->id, 'thread_id' => $thread->id, 'snoozed_until' => now()->subHour()]), 'Back from snooze'],
        'subWithPush' => [fn (Thread $thread) => ThreadRepository::factory()->create(['thread_id' => subOf($thread)->id, 'last_pushed_sha' => 'def456']), null],
    ];
    $threads = array_map(function (array $case) use ($owner): Thread {
        $case[0]($thread = mergedThreadOf($owner));

        return $thread;
    }, $cases);

    expect(viewerStatesOf(viewerRows($owner), $threads))->toBe(array_map(fn (array $case): array => ['your_turn', $case[1]], $cases));
});

it('counts only the sub-threads that ask somebody else as waiting, once the thread is merged', function () {
    [$owner, $teammate] = User::factory()->count(2)->create();
    $thread = mergedThreadOf($owner);
    subOf($thread, $teammate->id);
    subOf($thread, $teammate->id)->update(['open_questions' => [['id' => 'form', 'userId' => $teammate->id, 'runId' => null, 'questions' => [['text' => 'Which form?']]]]]);

    expect(viewerStatesOf(viewerRows($owner), compact('thread')))->toBe(['thread' => ['waiting_on_others', '1 of 2 sub-threads · waiting on others']]);
});

it('tells a teammate that a merged thread waits on its owner while something failed or is blocked', function (Closure $stop) {
    $owner = User::factory()->create(['name' => 'Sam Lee']);
    $stop($thread = mergedThreadOf($owner));

    expect(viewerRows($owner)[$thread->public_id]['viewerState'])->toBe('needs_you')
        ->and(ThreadList::rowFor(User::factory()->create(), $thread))->toMatchArray(['viewerState' => 'waiting_on_others', 'stateLine' => 'Waiting on Sam Lee']);
})->with([
    'its last request failed' => [fn (Thread $thread) => turnThatEnded($thread, 1, TurnState::Failed)],
    'it is blocked' => [fn (Thread $thread) => $thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit])],
    'a sub-thread failed' => [fn (Thread $thread) => YakTask::factory()->create(['thread_id' => Thread::factory()->child($thread)->create(['created_by_user_id' => $thread->created_by_user_id, 'failure_retries' => 2])->id, 'status' => TaskStatus::Failed])],
]);

it('says how the last turn ended and that a recording turn runs', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $mine = fn (): Thread => Thread::factory()->create(['created_by_user_id' => $owner->id]);
    [$stopped, $paused, $recording] = [$mine(), $mine(), $mine()];
    turnThatEnded($stopped, 1, TurnState::Interrupted);
    turnThatEnded($paused, 1, TurnState::StoppedByGuard);
    greenPullRequest($recording);
    walkthroughPrompt(liveTurnOn($recording), ['intent' => 'record_walkthrough', 'author_user_id' => $owner->id]);

    expect(viewerStatesOf(viewerRows($owner), compact('stopped', 'paused', 'recording')))->toBe([
        'stopped' => ['your_turn', 'Stopped'],
        'paused' => ['your_turn', 'Paused after a long run'],
        'recording' => ['working', 'Recording walkthrough'],
    ]);
});

it('shows a recording whose checks still fail as failed, and one that hit an error as quiet', function () {
    $owner = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    greenPullRequest($thread);
    $run = turnThatEnded($thread, 1);
    walkthroughPrompt($run, ['intent' => 'record_walkthrough', 'source' => 'system']);
    $stoppedIds = fn (): array => ThreadRequestStatus::scope(Thread::query()->withoutGlobalScopes(), ['stopped'])->pluck('id')->all();
    $run->update(['last_result_event' => ['is_error' => true, 'result' => 'Overloaded']]);

    expect(viewerRows($owner)[$thread->public_id]['isFailed'])->toBeFalse()
        ->and($stoppedIds())->toBe([])
        ->and(ThreadRequestStatus::for($thread)['key'])->not->toBe('stopped');

    $run->update(['last_result_event' => ['is_error' => true, 'walkthrough_checks_failed' => true, 'result' => 'Visual capture: failed']]);

    expect(viewerRows($owner)[$thread->public_id])->toMatchArray(['isFailed' => true, 'needsYouLabel' => 'Failed', 'needsYouDetail' => 'Walkthrough checks still fail'])
        ->and($stoppedIds())->toBe([$thread->id])
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('stopped');
});

it('lists a teleported thread for whoever has it, and stops asking what blocked Yak', function () {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $sam = User::factory()->create();
    $device = Device::factory()->create(['user_id' => $jane->id, 'name' => 'Work Mac']);
    $thread = Thread::factory()->ownedByDevice($device->id)->create(['created_by_user_id' => $jane->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $sam->id, 'turn_state' => TurnState::Completed]);
    $blocked = Thread::factory()->create(['created_by_user_id' => $jane->id, 'blocked_reason' => ThreadBlockReason::AccountInvalid]);

    expect(viewerStatesOf(viewerRows($jane), compact('thread')))->toBe(['thread' => ['teleported', 'On Work Mac']])
        ->and(viewerRows($jane)[$blocked->public_id]['viewerState'])->toBe('needs_you')
        ->and(viewerStatesOf(viewerRows($sam), compact('thread')))->toBe(['thread' => ['waiting_on_others', 'On Jane’s computer']]);

    $blocked->update(['owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $device->id]);

    expect(viewerRows($jane)[$blocked->public_id])->toMatchArray(['viewerState' => 'teleported', 'needsYouReason' => null]);
});
