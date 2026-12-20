<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\ThreadReviews;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const THREAD_REVIEWS_PR_URL = 'https://github.com/acme/widgets/pull/42';

beforeEach(function () {
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true, 'is_active' => true]);
    $this->thread = Thread::factory()->create();
    $this->holder = ThreadRepository::factory()->create([
        'thread_id' => $this->thread->id,
        'repo' => 'acme/widgets',
        'pull_request_number' => 42,
        'pull_request_url' => THREAD_REVIEWS_PR_URL,
        'pull_request_state' => 'open',
        'pull_request_head_sha' => 'head-2',
    ]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function threadReviewTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + [
        'mode' => TaskMode::Review,
        'repo' => 'acme/widgets',
        'pr_url' => THREAD_REVIEWS_PR_URL,
        'status' => TaskStatus::Success,
    ]);
}

/**
 * A posted review of the pull request, by default at the head, with a quick-looking round.
 *
 * @param  array<string, mixed>  $attributes
 */
function threadPostedReview(array $attributes = [], ?YakTask $task = null): PrReview
{
    return PrReview::factory()->create($attributes + [
        'yak_task_id' => ($task ?? threadReviewTask())->id,
        'repo' => 'acme/widgets',
        'pr_number' => 42,
        'pr_url' => THREAD_REVIEWS_PR_URL,
        'commit_sha_reviewed' => 'head-2',
        'verdict' => 'Approve with suggestions',
        'risk_assessment' => ['risk' => 'low'],
        'pipeline' => ['decision' => ['ran' => false, 'skip' => 'no_trigger']],
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function threadReviewFinding(PrReview $review, array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create($attributes + ['pr_review_id' => $review->id, 'pr_url' => THREAD_REVIEWS_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42]);
}

function threadReviewRow(?Thread $thread = null): array
{
    $rows = app(ThreadReviews::class)->forThread($thread ?? test()->thread);

    expect($rows)->toHaveCount(1);

    return $rows[0];
}

it('returns nothing for a thread without a pull request', function () {
    expect(app(ThreadReviews::class)->forThread(Thread::factory()->create()))->toBe([]);
});

it('names the pull request', function () {
    expect(threadReviewRow()['pullRequest'])->toBe(['number' => 42, 'repo' => 'acme/widgets', 'url' => THREAD_REVIEWS_PR_URL, 'headSha' => 'head-2']);
});

it('says reviews are off for a repository that does not review and has no review', function () {
    $this->repository->update(['pr_review_enabled' => false]);

    expect(threadReviewRow()['state'])->toBe('off');
});

it('says none when nothing happened yet', function () {
    expect(threadReviewRow())->toMatchArray(['state' => 'none', 'round' => 0, 'verdict' => null, 'reviewedSha' => null, 'isBehindHead' => false, 'deep' => null, 'failure' => null, 'tier' => null, 'teammates' => []]);
});

it('says off, not skipped, for a repository with reviews off that recorded a skip', function () {
    $this->repository->update(['pr_review_enabled' => false]);
    PrReviewSkip::factory()->create(['pr_url' => THREAD_REVIEWS_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => 'review_disabled']);

    expect(threadReviewRow())->toMatchArray(['state' => 'off', 'skip' => null]);
});

it('says skipped, with the reason, when Yak recorded a skip', function () {
    PrReviewSkip::factory()->create(['pr_url' => THREAD_REVIEWS_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => 'yak_authored_self_review_off', 'reason' => 'Yak-authored, self-review off']);

    expect(threadReviewRow())->toMatchArray(['state' => 'skipped', 'skip' => ['code' => 'yak_authored_self_review_off', 'reason' => 'Yak-authored, self-review off']]);
});

it('no longer says skipped once a review task came after the skip', function () {
    PrReviewSkip::factory()->create(['pr_url' => THREAD_REVIEWS_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'skipped_at' => now()->subHour()]);
    threadReviewTask(['status' => TaskStatus::Pending]);

    expect(threadReviewRow())->toMatchArray(['state' => 'queued', 'skip' => null]);
});

it('says queued for a pending review task and reviewing for a running one', function () {
    $task = threadReviewTask(['status' => TaskStatus::Pending]);
    expect(threadReviewRow()['state'])->toBe('queued');

    $task->update(['status' => TaskStatus::Running]);
    expect(threadReviewRow()['state'])->toBe('reviewing');
});

it('says queued for a second round waiting behind a posted review, and stale-free reviewing while it runs', function () {
    threadPostedReview();
    $task = threadReviewTask(['status' => TaskStatus::Pending]);

    expect(threadReviewRow())->toMatchArray(['state' => 'queued', 'round' => 1]);

    $task->update(['status' => TaskStatus::Running]);
    expect(threadReviewRow()['state'])->toBe('reviewing');
});

it('says reviewed with the round, scope, verdict and reviewed commit', function () {
    threadPostedReview(['review_scope' => 'incremental', 'incremental_base_sha' => 'base']);

    expect(threadReviewRow())->toMatchArray(['state' => 'reviewed', 'round' => 1, 'scope' => 'incremental', 'reviewedSha' => 'head-2', 'isBehindHead' => false, 'verdict' => 'Approve with suggestions']);
});

it('numbers the round by every review of the pull request and reads the latest one that is not dismissed', function () {
    threadPostedReview(['dismissed_at' => now()]);
    threadPostedReview(['verdict' => 'Approve']);
    threadPostedReview(['verdict' => 'Request changes', 'commit_sha_reviewed' => 'head-2']);

    expect(threadReviewRow())->toMatchArray(['round' => 3, 'verdict' => 'Request changes']);
});

it('says stale when the head moved since the review', function () {
    threadPostedReview(['commit_sha_reviewed' => 'head-1']);

    expect(threadReviewRow())->toMatchArray(['state' => 'stale', 'isBehindHead' => true, 'reviewedSha' => 'head-1']);
});

it('says deep running, with the deep state, while the deep review runs', function () {
    threadPostedReview(['deep_review' => ['status' => 'running']]);

    expect(threadReviewRow())->toMatchArray(['state' => 'deep_running', 'deep' => ['state' => 'running', 'heldUntil' => null, 'percent' => null]]);
});

it('says deep failed, not running, when the review task died during the deep review', function (TaskStatus $status) {
    threadPostedReview(['deep_review' => ['status' => 'running']], threadReviewTask(['status' => $status, 'error_log' => 'The worker stopped.']));

    expect(threadReviewRow())->toMatchArray(['state' => 'deep_failed', 'failure' => ['kind' => 'other', 'resetsAt' => null, 'message' => 'The worker stopped.']]);
})->with([TaskStatus::Failed, TaskStatus::Expired]);

it('says deep held with when it starts and how full the account is', function () {
    $until = now()->addMinutes(30)->toIso8601String();
    threadPostedReview(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 91, 'until' => $until]]]);

    expect(threadReviewRow())->toMatchArray(['state' => 'deep_held', 'deep' => ['state' => 'held', 'heldUntil' => $until, 'percent' => 91]]);
});

it('says the deep review failed, not held, when a held one failed', function () {
    threadPostedReview(['deep_review' => ['status' => 'failed', 'failure_kind' => 'timeout', 'held' => ['account' => 'Shared', 'percent' => 91, 'until' => now()->toIso8601String()]]]);

    expect(threadReviewRow())->toMatchArray(['state' => 'deep_failed', 'deep' => ['state' => 'failed', 'heldUntil' => null, 'percent' => null]]);
});

it('says deep failed with the kind, reset time and message, and the fast review stands', function () {
    threadPostedReview(['deep_review' => ['status' => 'failed', 'failure' => 'The Claude account reached its usage limit.', 'failure_kind' => 'usage_limit', 'resets_at' => '2026-12-17T14:00:00+00:00']]);

    expect(threadReviewRow())->toMatchArray([
        'state' => 'deep_failed',
        'failure' => ['kind' => 'usage_limit', 'resetsAt' => '2026-12-17T14:00:00+00:00', 'message' => 'The Claude account reached its usage limit.'],
        'deep' => ['state' => 'failed', 'heldUntil' => null, 'percent' => null],
    ]);
});

it('says deep failed with kind other for a deep failure stored before kinds existed', function () {
    threadPostedReview(['deep_review' => ['status' => 'failed', 'failure' => 'The agent run failed.']]);

    expect(threadReviewRow()['failure'])->toBe(['kind' => 'other', 'resetsAt' => null, 'message' => 'The agent run failed.']);
});

it('says stale rather than deep failed when the head also moved', function () {
    threadPostedReview(['commit_sha_reviewed' => 'head-1', 'deep_review' => ['status' => 'failed']]);

    expect(threadReviewRow()['state'])->toBe('stale');
});

it('says failed with the kind and reset time of a review that stopped on the usage limit', function () {
    $resetsAt = CarbonImmutable::parse('2026-12-17 14:00:00', 'UTC');
    threadReviewTask([
        'status' => TaskStatus::Failed,
        'failure_kind' => ReviewFailureKind::UsageLimit,
        'resets_at' => $resetsAt,
        'stop_summary' => "Yak's Claude account hit its usage limit, so Yak stopped before finishing. The limit resets at 14:00 UTC.",
    ]);

    expect(threadReviewRow())->toMatchArray(['state' => 'failed', 'failure' => [
        'kind' => 'usage_limit',
        'resetsAt' => $resetsAt->toIso8601String(),
        'message' => "Yak's Claude account hit its usage limit, so Yak stopped before finishing. The limit resets at 14:00 UTC.",
    ]]);
});

it('says failed with kind other and the error for a failed review task without a kind', function () {
    threadReviewTask(['status' => TaskStatus::Failed, 'error_log' => 'boom']);

    expect(threadReviewRow()['failure'])->toBe(['kind' => 'other', 'resetsAt' => null, 'message' => 'boom']);
});

it('says failed for a second round that failed after a posted review', function () {
    threadPostedReview();
    threadReviewTask(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::Timeout, 'stop_summary' => 'Timed out.']);

    expect(threadReviewRow())->toMatchArray(['state' => 'failed', 'round' => 1, 'failure' => ['kind' => 'timeout', 'resetsAt' => null, 'message' => 'Timed out.']]);
});

it('ignores a failed task that is older than the review it led to', function () {
    threadReviewTask(['status' => TaskStatus::Failed]);
    threadPostedReview();

    expect(threadReviewRow()['state'])->toBe('reviewed');
});

it('counts open findings by kind, with the addressed ones apart', function () {
    $review = threadPostedReview();
    threadReviewFinding($review, ['severity' => 'must_fix']);
    threadReviewFinding($review, ['severity' => 'should_fix']);
    threadReviewFinding($review, ['severity' => 'should_fix', 'resolution_status' => 'still_outstanding']);
    threadReviewFinding($review, ['severity' => 'consider']);
    threadReviewFinding($review, ['severity' => 'consider', 'is_question' => true]);
    threadReviewFinding($review, ['severity' => 'must_fix', 'resolution_status' => 'fixed']);
    threadReviewFinding($review, ['severity' => 'should_fix', 'resolution_status' => 'withdrawn']);
    threadReviewFinding($review, ['severity' => 'consider', 'resolution_status' => 'wont_fix']);
    threadReviewFinding($review, ['severity' => 'should_fix', 'placement' => 'capped']);

    $row = threadReviewRow();

    expect($row['counts'])->toBe(['mustFix' => 1, 'shouldFix' => 3, 'questions' => 1, 'nits' => 1])
        ->and($row['findings'])->toBe(['open' => 6, 'addressed' => 3, 'total' => 9, 'notPosted' => 1]);
});

it('counts the findings of the latest round that is not dismissed, and leaves out a dismissed review', function () {
    $first = threadPostedReview(['commit_sha_reviewed' => 'head-1']);
    threadReviewFinding($first, ['severity' => 'must_fix', 'round' => 1]);
    $dismissed = threadPostedReview(['dismissed_at' => now()]);
    threadReviewFinding($dismissed, ['severity' => 'must_fix']);
    $latest = threadPostedReview();
    threadReviewFinding($latest, ['severity' => 'should_fix', 'round' => 3]);

    expect(threadReviewRow()['counts'])->toMatchArray(['mustFix' => 0, 'shouldFix' => 1]);
});

it('keeps an earlier finding open only when the latest round carried it forward', function () {
    $first = threadPostedReview(['commit_sha_reviewed' => 'head-1']);
    threadReviewFinding($first, ['severity' => 'must_fix', 'placement' => 'inline', 'resolution_status' => 'still_outstanding']);
    threadReviewFinding($first, ['severity' => 'should_fix', 'placement' => 'inline', 'resolution_status' => 'fixed']);
    threadReviewFinding($first, ['severity' => 'must_fix', 'placement' => 'body']);
    threadReviewFinding($first, ['severity' => 'should_fix', 'placement' => 'capped']);
    threadReviewFinding($first, ['severity' => 'must_fix', 'placement' => 'inline']);
    threadPostedReview();

    $row = threadReviewRow();

    expect($row['counts'])->toMatchArray(['mustFix' => 1, 'shouldFix' => 0])
        ->and($row['findings'])->toBe(['open' => 1, 'addressed' => 1, 'total' => 2, 'notPosted' => 0]);
});

it('keeps a carried-forward finding open after a full round dismissed its review', function () {
    $first = threadPostedReview(['commit_sha_reviewed' => 'head-1', 'dismissed_at' => now()]);
    threadReviewFinding($first, ['severity' => 'must_fix', 'placement' => 'inline', 'resolution_status' => 'still_outstanding']);
    threadReviewFinding($first, ['severity' => 'should_fix', 'placement' => 'inline']);
    threadPostedReview();

    expect(threadReviewRow()['counts'])->toMatchArray(['mustFix' => 1, 'shouldFix' => 0]);
});

it('keeps findings of another pull request out', function () {
    $review = threadPostedReview();
    threadReviewFinding($review);
    PrReviewFinding::factory()->create(['pr_url' => 'https://github.com/acme/widgets/pull/43', 'pr_review_id' => $review->id]);

    expect(threadReviewRow()['findings']['total'])->toBe(1);
});

it('is quick when no round needed a deep review, raised a must-fix or judged the risk anything but low', function () {
    $review = threadPostedReview();
    threadReviewFinding($review, ['severity' => 'should_fix']);

    expect(threadReviewRow()['tier'])->toBe(['level' => 'quick', 'reasons' => []]);
});

it('is careful, with the reason, when a review called for a deep review', function (array $attributes) {
    threadPostedReview($attributes);

    expect(threadReviewRow()['tier'])->toMatchArray(['level' => 'careful'])
        ->and(array_column(threadReviewRow()['tier']['reasons'], 'code'))->toBe(['deep_review']);
})->with([
    'the deep review ran' => [['pipeline' => ['decision' => ['ran' => true]], 'deep_review' => ['status' => 'done']]],
    'the planner failed' => [['pipeline' => ['decision' => ['ran' => false, 'skip' => 'planner_failed']]]],
]);

it('is careful for a must-fix finding and high risk', function () {
    $review = threadPostedReview(['risk_assessment' => ['risk' => 'high']]);
    threadReviewFinding($review, ['severity' => 'must_fix', 'resolution_status' => 'fixed']);

    expect(array_column(threadReviewRow()['tier']['reasons'], 'code'))->toBe(['must_fix', 'high_risk']);
});

it('is careful for a risk stored as unknown or empty', function (?string $risk) {
    threadPostedReview(['risk_assessment' => ['event' => 'COMMENT', 'risk' => $risk]]);

    expect(threadReviewRow()['tier'])->toMatchArray(['level' => 'careful'])
        ->and(array_column(threadReviewRow()['tier']['reasons'], 'code'))->toBe(['unknown_risk']);
})->with(['unknown' => ['unknown'], 'empty' => [null]]);

it('does not call a review stored before risk was recorded unknown', function () {
    threadPostedReview(['risk_assessment' => ['event' => 'COMMENT']]);

    expect(threadReviewRow()['tier'])->toBe(['level' => 'quick', 'reasons' => []]);
});

it('does not count a withdrawn or question finding as a must-fix', function () {
    $review = threadPostedReview();
    threadReviewFinding($review, ['severity' => 'must_fix', 'resolution_status' => 'withdrawn']);
    threadReviewFinding($review, ['severity' => 'must_fix', 'is_question' => true]);

    expect(threadReviewRow()['tier']['level'])->toBe('quick');
});

it('only goes up: a later quick round keeps a pull request careful that an earlier round made careful', function () {
    $first = threadPostedReview(['commit_sha_reviewed' => 'head-1']);
    threadReviewFinding($first, ['severity' => 'must_fix', 'resolution_status' => 'fixed']);
    threadPostedReview();

    expect(threadReviewRow()['tier'])->toMatchArray(['level' => 'careful'])
        ->and(array_column(threadReviewRow()['tier']['reasons'], 'code'))->toBe(['must_fix']);
});

it('goes up for a round raising a must-fix after a quick first round', function () {
    threadPostedReview(['commit_sha_reviewed' => 'head-1']);
    expect(threadReviewRow()['tier']['level'])->toBe('quick');

    $second = threadPostedReview();
    threadReviewFinding($second, ['severity' => 'must_fix']);

    expect(threadReviewRow()['tier']['level'])->toBe('careful');
});

it('is careful while a teammate asks for changes, whatever the rounds say', function () {
    threadPostedReview();
    $this->holder->update(['pull_request_reviews' => ['sam-dev' => ['state' => 'changes_requested', 'commitSha' => 'head-2']]]);

    expect(threadReviewRow()['tier'])->toMatchArray(['level' => 'careful'])
        ->and(array_column(threadReviewRow()['tier']['reasons'], 'code'))->toBe(['changes_requested']);
});

it('is careful from a teammate asking for changes before Yak reviewed', function () {
    $this->holder->update(['pull_request_reviews' => ['sam-dev' => ['state' => 'changes_requested', 'commitSha' => 'head-2']]]);

    expect(threadReviewRow()['tier']['level'])->toBe('careful');
});

it('lists teammates with their state and the review threads still open', function () {
    $this->holder->update([
        'pull_request_reviews' => [
            'sam-dev' => ['state' => 'changes_requested', 'commitSha' => 'head-2'],
            'kim' => ['state' => 'approved', 'commitSha' => 'head-2'],
            'lee' => ['state' => 'dismissed', 'commitSha' => 'head-1'],
        ],
        'pull_request_requested_reviewers' => ['robin'],
    ]);
    foreach ([['sam-dev', false], ['Sam-Dev', false], ['sam-dev', true], ['kim', false]] as $index => [$author, $isResolved]) {
        PrTeammateReviewThread::factory()->create(['pr_url' => THREAD_REVIEWS_PR_URL, 'repo' => 'acme/widgets', 'github_thread_id' => "T{$index}", 'author_login' => $author, 'is_resolved' => $isResolved]);
    }

    expect(threadReviewRow()['teammates'])->toBe([
        ['login' => 'kim', 'state' => 'approved', 'openThreads' => 1],
        ['login' => 'robin', 'state' => 'requested', 'openThreads' => 0],
        ['login' => 'sam-dev', 'state' => 'changes_requested', 'openThreads' => 2],
    ]);
});

it('lists a person who only commented in a thread as having commented', function () {
    PrTeammateReviewThread::factory()->create(['pr_url' => THREAD_REVIEWS_PR_URL, 'repo' => 'acme/widgets', 'author_login' => 'kim', 'is_resolved' => false]);

    expect(threadReviewRow()['teammates'])->toBe([['login' => 'kim', 'state' => 'commented', 'openThreads' => 1]]);
});

it('reads teammates from the stored reviews when the pull request row has none, and never lets a comment replace a verdict', function () {
    foreach ([['sam-dev', 'changes_requested', 1], ['sam-dev', 'commented', 2], ['kim', 'dismissed', 3], ['lee', 'approved', 4]] as [$login, $state, $id]) {
        PrTeammateReview::factory()->create(['pr_url' => THREAD_REVIEWS_PR_URL, 'repo' => 'acme/widgets', 'github_review_id' => $id, 'author_login' => $login, 'state' => $state]);
    }

    expect(threadReviewRow()['teammates'])->toBe([
        ['login' => 'lee', 'state' => 'approved', 'openThreads' => 0],
        ['login' => 'sam-dev', 'state' => 'changes_requested', 'openThreads' => 0],
    ]);
});

it('does not list a requested reviewer who already reviewed', function () {
    $this->holder->update(['pull_request_reviews' => ['kim' => ['state' => 'approved', 'commitSha' => 'head-2']], 'pull_request_requested_reviewers' => ['kim']]);

    expect(threadReviewRow()['teammates'])->toBe([['login' => 'kim', 'state' => 'approved', 'openThreads' => 0]]);
});

it('returns one row per pull request, including those of sub-threads, with the thread each belongs to', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/widgets', 'pull_request_number' => 43, 'pull_request_url' => 'https://github.com/acme/widgets/pull/43', 'pull_request_head_sha' => 'c']);
    ThreadRepository::factory()->context()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/other', 'pull_request_number' => 5, 'pull_request_url' => 'https://github.com/acme/other/pull/5']);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/no-pr']);

    $rows = app(ThreadReviews::class)->forThread($this->thread);

    expect(array_column(array_column($rows, 'pullRequest'), 'number'))->toBe([42, 43])
        ->and(array_column($rows, 'threadId'))->toBe([$this->thread->id, $child->id]);
});

it('does not read the reviews of a sub-thread when asked for another thread', function () {
    $other = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $other->id, 'repo' => 'acme/widgets', 'pull_request_number' => 50, 'pull_request_url' => 'https://github.com/acme/widgets/pull/50']);

    expect(array_column(array_column(app(ThreadReviews::class)->forThread($this->thread), 'pullRequest'), 'number'))->toBe([42]);
});

it('flags the thread that owns the pull request as primary', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => THREAD_REVIEWS_PR_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets']);

    expect(threadReviewRow()['isPrimary'])->toBeTrue();
});

it('flags a thread that is not the owner of the pull request as not primary', function () {
    $owner = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $owner->id, 'pr_url' => THREAD_REVIEWS_PR_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets']);

    expect(threadReviewRow()['isPrimary'])->toBeFalse();
});

it('flags a guest thread, one a summon opened on a pull request Yak did not open, as not primary', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => THREAD_REVIEWS_PR_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets', 'targets_external_pr' => true]);

    expect(threadReviewRow()['isPrimary'])->toBeFalse();
});

it('treats the owner as primary on both the main thread and a sub-thread that holds the pull request', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    $this->holder->update(['thread_id' => $child->id]);
    YakTask::factory()->create(['thread_id' => $child->id, 'pr_url' => THREAD_REVIEWS_PR_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets']);

    expect(threadReviewRow()['isPrimary'])->toBeTrue();
});

it('is primary when nothing records an owner', function () {
    expect(threadReviewRow()['isPrimary'])->toBeTrue();
});

it('has one owner when several threads hold the pull request and nothing records one', function () {
    $other = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $other->id, 'repo' => 'acme/widgets', 'pull_request_number' => 42, 'pull_request_url' => THREAD_REVIEWS_PR_URL, 'pull_request_state' => 'open']);
    $this->holder->update(['pull_request_state' => 'open']);

    expect(threadReviewRow()['isPrimary'])->toBeTrue()
        ->and(threadReviewRow($other)['isPrimary'])->toBeFalse();

    $this->thread->update(['status' => ThreadStatus::Closed]);

    expect(threadReviewRow($this->thread->fresh())['isPrimary'])->toBeFalse()
        ->and(threadReviewRow($other)['isPrimary'])->toBeTrue();
});

it('never gives a shared pull request to a guest thread', function () {
    $other = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $other->id, 'repo' => 'acme/widgets', 'pull_request_number' => 42, 'pull_request_url' => THREAD_REVIEWS_PR_URL, 'pull_request_state' => 'open']);
    $this->holder->update(['pull_request_state' => 'open']);
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => THREAD_REVIEWS_PR_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets', 'targets_external_pr' => true]);

    expect(threadReviewRow()['isPrimary'])->toBeFalse()
        ->and(threadReviewRow($other)['isPrimary'])->toBeTrue();
});

it('builds the rows from the database alone, in a fixed number of queries', function () {
    Http::preventStrayRequests();
    $review = threadPostedReview();
    threadReviewFinding($review);
    $this->holder->update(['pull_request_reviews' => ['kim' => ['state' => 'approved', 'commitSha' => 'x']]]);
    foreach (range(43, 47) as $number) {
        $url = "https://github.com/acme/service-{$number}/pull/{$number}";
        ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => "acme/service-{$number}", 'pull_request_number' => $number, 'pull_request_url' => $url]);
        $other = PrReview::factory()->create(['pr_url' => $url, 'repo' => "acme/service-{$number}", 'pr_number' => $number, 'yak_task_id' => threadReviewTask(['repo' => "acme/service-{$number}", 'pr_url' => $url])->id]);
        PrReviewFinding::factory()->create(['pr_review_id' => $other->id, 'pr_url' => $url]);
    }

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    app(ThreadReviews::class)->forThread($this->thread);
    $withSix = $queries;

    ThreadRepository::where('pull_request_number', '>', 43)->delete();
    $queries = 0;
    app(ThreadReviews::class)->forThread($this->thread);

    expect($withSix - $queries)->toBe(0);
});
