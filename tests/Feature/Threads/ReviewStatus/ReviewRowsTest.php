<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ReviewStatusData;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadReviews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const REVIEW_ROWS_URL = 'https://github.com/acme/widgets/pull/42';

beforeEach(function (): void {
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true]);
    $this->thread = Thread::factory()->create();
    $this->holder = ThreadRepository::factory()->withPullRequest(42)->create(['thread_id' => $this->thread->id, 'pull_request_head_sha' => 'head-2']);
    $this->reviewTask = null;
});

/** @param  array<string, mixed>  $attributes */
function reviewRowsTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + ['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_url' => REVIEW_ROWS_URL, 'status' => TaskStatus::Success]);
}

/**
 * A posted review at the head with a quick-looking round. The reviews of a test share one task.
 *
 * @param  array<string, mixed>  $attributes
 */
function reviewRowsReview(array $attributes = []): PrReview
{
    test()->reviewTask ??= reviewRowsTask();

    return PrReview::factory()->create($attributes + [
        'yak_task_id' => test()->reviewTask->id,
        'repo' => 'acme/widgets',
        'pr_number' => 42,
        'pr_url' => REVIEW_ROWS_URL,
        'commit_sha_reviewed' => 'head-2',
        'risk_assessment' => ['risk' => 'low'],
        'pipeline' => ['decision' => ['ran' => false, 'skip' => 'no_trigger']],
    ]);
}

/** @param  array<string, mixed>  $attributes */
function reviewRowsFinding(PrReview $review, array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create($attributes + ['pr_review_id' => $review->id, 'pr_url' => REVIEW_ROWS_URL, 'repo' => 'acme/widgets']);
}

/** @return array<string, mixed> */
function reviewRow(?Thread $thread = null): array
{
    $rows = app(ThreadReviews::class)->forThread($thread ?? test()->thread);

    expect($rows)->toHaveCount(1);

    return $rows[0];
}

/** @return list<string> */
function reviewRowReasons(): array
{
    return array_column(reviewRow()['tier']['reasons'], 'code');
}

it('names the pull request and says none before anything happened, or off when reviews are off', function (): void {
    expect(app(ThreadReviews::class)->forThread(Thread::factory()->create()))->toBe([]);

    $row = reviewRow();

    expect($row['pullRequest'])->toBe(['number' => 42, 'repo' => 'acme/widgets', 'url' => REVIEW_ROWS_URL, 'headSha' => 'head-2'])
        ->and($row)->toMatchArray(['state' => 'none', 'round' => 0, 'verdict' => null, 'reviewedSha' => null, 'isBehindHead' => false, 'deep' => null, 'failure' => null, 'tier' => null, 'teammates' => []]);

    $this->repository->update(['pr_review_enabled' => false]);
    expect(reviewRow()['state'])->toBe('off');

    PrReviewSkip::factory()->create(['pr_url' => REVIEW_ROWS_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => 'review_disabled']);
    expect(reviewRow())->toMatchArray(['state' => 'off', 'skip' => null]);
});

it('follows the review task: skipped, queued, reviewing and failed', function (): void {
    PrReviewSkip::factory()->create(['pr_url' => REVIEW_ROWS_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => 'yak_authored_self_review_off', 'reason' => 'Yak-authored, self-review off', 'skipped_at' => now()->subHour()]);
    expect(reviewRow())->toMatchArray(['state' => 'skipped', 'skip' => ['code' => 'yak_authored_self_review_off', 'reason' => 'Yak-authored, self-review off']]);

    $task = reviewRowsTask(['status' => TaskStatus::Pending]);
    expect(reviewRow())->toMatchArray(['state' => 'queued', 'skip' => null]);

    $task->update(['status' => TaskStatus::Running]);
    expect(reviewRow()['state'])->toBe('reviewing');

    $task->update(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHours(4), 'stop_summary' => 'Limit reached.']);
    expect(reviewRow())->toMatchArray(['state' => 'failed', 'failure' => ['kind' => 'usage_limit', 'resetsAt' => now()->addHours(4)->toIso8601String(), 'message' => 'Limit reached.']]);

    $task->forceFill(['failure_kind' => null, 'resets_at' => null, 'stop_summary' => null, 'error_log' => 'boom'])->save();
    expect(reviewRow()['failure'])->toBe(['kind' => 'other', 'resetsAt' => null, 'message' => 'boom']);
});

it('lets a task newer than the posted review speak for the pull request, never an older one', function (): void {
    reviewRowsTask(['status' => TaskStatus::Failed]);
    reviewRowsReview();
    expect(reviewRow()['state'])->toBe('reviewed');

    $second = reviewRowsTask(['status' => TaskStatus::Pending]);
    expect(reviewRow())->toMatchArray(['state' => 'queued', 'round' => 1]);

    $second->update(['status' => TaskStatus::Running]);
    expect(reviewRow()['state'])->toBe('reviewing');

    $second->update(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::Timeout, 'stop_summary' => 'Timed out.']);
    expect(reviewRow())->toMatchArray(['state' => 'failed', 'round' => 1, 'failure' => ['kind' => 'timeout', 'resetsAt' => null, 'message' => 'Timed out.']]);
});

it('says reviewed with scope and verdict, and stale once the head moved, even over a failed deep review', function (): void {
    $review = reviewRowsReview(['review_scope' => 'incremental', 'incremental_base_sha' => 'base']);
    expect(reviewRow())->toMatchArray(['state' => 'reviewed', 'round' => 1, 'scope' => 'incremental', 'reviewedSha' => 'head-2', 'isBehindHead' => false, 'verdict' => 'Approve with suggestions']);

    $review->update(['commit_sha_reviewed' => 'head-1']);
    expect(reviewRow())->toMatchArray(['state' => 'stale', 'isBehindHead' => true, 'reviewedSha' => 'head-1']);

    $review->update(['deep_review' => ['status' => 'failed']]);
    expect(reviewRow()['state'])->toBe('stale');
});

it('numbers the round by every review and reads the latest one that is not dismissed', function (): void {
    reviewRowsReview(['dismissed_at' => now()]);
    reviewRowsReview(['verdict' => 'Approve']);
    reviewRowsReview(['verdict' => 'Request changes']);
    reviewRowsReview(['verdict' => 'Approve', 'dismissed_at' => now()]);

    expect(reviewRow())->toMatchArray(['round' => 3, 'verdict' => 'Request changes']);
});

it('says how the deep review stands: running, held or failed', function (): void {
    $review = reviewRowsReview(['deep_review' => ['status' => 'running']]);
    expect(reviewRow())->toMatchArray(['state' => 'deep_running', 'deep' => ['state' => 'running', 'heldUntil' => null, 'percent' => null]]);

    $held = ['account' => 'Shared', 'percent' => 91, 'until' => now()->addMinutes(30)->toIso8601String()];
    $review->update(['deep_review' => ['status' => 'pending', 'held' => $held]]);
    expect(reviewRow())->toMatchArray(['state' => 'deep_held', 'deep' => ['state' => 'held', 'heldUntil' => $held['until'], 'percent' => 91]]);

    $review->update(['deep_review' => ['status' => 'failed', 'failure_kind' => 'usage_limit', 'resets_at' => '2026-03-11T14:00:00+00:00', 'failure' => 'The Claude account reached its usage limit.', 'held' => $held]]);
    expect(reviewRow())->toMatchArray([
        'state' => 'deep_failed',
        'failure' => ['kind' => 'usage_limit', 'resetsAt' => '2026-03-11T14:00:00+00:00', 'message' => 'The Claude account reached its usage limit.'],
        'deep' => ['state' => 'failed', 'heldUntil' => null, 'percent' => null],
    ]);

    $review->update(['deep_review' => ['status' => 'failed', 'failure' => 'The agent run failed.']]);
    expect(reviewRow()['failure'])->toBe(['kind' => 'other', 'resetsAt' => null, 'message' => 'The agent run failed.']);
});

it('says the deep review failed when the review task died while it ran', function (): void {
    foreach ([TaskStatus::Failed, TaskStatus::Expired] as $status) {
        $this->reviewTask = reviewRowsTask(['status' => $status, 'error_log' => "The worker stopped: {$status->value}."]);
        reviewRowsReview(['deep_review' => ['status' => 'running']]);

        expect(reviewRow())->toMatchArray(['state' => 'deep_failed', 'failure' => ['kind' => 'other', 'resetsAt' => null, 'message' => "The worker stopped: {$status->value}."]]);
    }
});

it('counts open findings by kind, with the addressed ones apart and those of other pull requests left out', function (): void {
    $review = reviewRowsReview();

    foreach ([
        ['severity' => 'must_fix'],
        ['severity' => 'should_fix'],
        ['severity' => 'should_fix', 'resolution_status' => 'still_outstanding'],
        ['severity' => 'consider'],
        ['severity' => 'consider', 'is_question' => true],
        ['severity' => 'must_fix', 'resolution_status' => 'fixed'],
        ['severity' => 'should_fix', 'resolution_status' => 'withdrawn'],
        ['severity' => 'consider', 'resolution_status' => 'wont_fix'],
        ['severity' => 'should_fix', 'placement' => 'capped'],
        ['pr_url' => 'https://github.com/acme/widgets/pull/43'],
    ] as $attributes) {
        reviewRowsFinding($review, $attributes);
    }

    $row = reviewRow();

    expect($row['counts'])->toBe(['mustFix' => 1, 'shouldFix' => 3, 'questions' => 1, 'nits' => 1])
        ->and($row['findings'])->toBe(['open' => 6, 'addressed' => 3, 'total' => 9, 'notPosted' => 1]);
});

it('replaces the findings of earlier rounds with those of a later full one', function (): void {
    reviewRowsFinding(reviewRowsReview(['commit_sha_reviewed' => 'head-1']), ['severity' => 'must_fix']);
    reviewRowsFinding(reviewRowsReview(['dismissed_at' => now()]), ['severity' => 'must_fix']);
    reviewRowsFinding(reviewRowsReview(), ['severity' => 'should_fix', 'round' => 3]);

    expect(reviewRow()['counts'])->toMatchArray(['mustFix' => 0, 'shouldFix' => 1]);
});

it('keeps an earlier finding only when a later full round carried it forward', function (bool $isDismissed): void {
    $first = reviewRowsReview(['commit_sha_reviewed' => 'head-1', 'dismissed_at' => $isDismissed ? now() : null]);
    reviewRowsFinding($first, ['severity' => 'must_fix', 'placement' => 'inline', 'resolution_status' => 'still_outstanding']);
    reviewRowsFinding($first, ['severity' => 'should_fix', 'placement' => 'inline', 'resolution_status' => 'fixed']);
    reviewRowsFinding($first, ['severity' => 'must_fix', 'placement' => 'body']);
    reviewRowsFinding($first, ['severity' => 'should_fix', 'placement' => 'capped']);
    reviewRowsFinding($first, ['severity' => 'must_fix', 'placement' => 'inline']);
    reviewRowsReview();

    $row = reviewRow();

    expect($row['counts'])->toMatchArray(['mustFix' => 1, 'shouldFix' => 0])
        ->and($row['findings'])->toBe(['open' => 1, 'addressed' => 1, 'total' => 2, 'notPosted' => 0]);
})->with(['earlier round stands' => false, 'earlier round dismissed' => true]);

it('is quick until something calls for care, and says why', function (): void {
    $review = reviewRowsReview();
    reviewRowsFinding($review, ['severity' => 'should_fix']);
    reviewRowsFinding($review, ['severity' => 'must_fix', 'resolution_status' => 'withdrawn']);
    reviewRowsFinding($review, ['severity' => 'must_fix', 'is_question' => true]);

    expect(reviewRow()['tier'])->toBe(['level' => 'quick', 'reasons' => []]);

    $review->update(['risk_assessment' => ['event' => 'COMMENT']]);
    expect(reviewRow()['tier'])->toBe(['level' => 'quick', 'reasons' => []]);

    foreach (['unknown', null] as $risk) {
        $review->update(['risk_assessment' => ['event' => 'COMMENT', 'risk' => $risk]]);

        expect(reviewRow()['tier']['level'])->toBe('careful')
            ->and(reviewRowReasons())->toBe(['unknown_risk']);
    }

    $review->update(['risk_assessment' => ['risk' => 'high']]);
    reviewRowsFinding($review, ['severity' => 'must_fix', 'resolution_status' => 'fixed']);
    expect(reviewRowReasons())->toBe(['must_fix', 'high_risk']);
});

it('is careful when a review called for a deep review', function (array $attributes): void {
    reviewRowsReview($attributes);

    expect(reviewRow()['tier']['level'])->toBe('careful')
        ->and(reviewRowReasons())->toBe(['deep_review']);
})->with([
    'the deep review ran' => [['pipeline' => ['decision' => ['ran' => true]], 'deep_review' => ['status' => 'done']]],
    'the planner failed' => [['pipeline' => ['decision' => ['ran' => false, 'skip' => 'planner_failed']]]],
]);

it('only goes up: a careful round stays careful, and a later must-fix raises a quick one', function (): void {
    reviewRowsReview(['commit_sha_reviewed' => 'head-1']);
    expect(reviewRow()['tier']['level'])->toBe('quick');

    reviewRowsFinding(reviewRowsReview(), ['severity' => 'must_fix', 'resolution_status' => 'fixed']);
    expect(reviewRow()['tier']['level'])->toBe('careful');

    reviewRowsReview();
    expect(reviewRow()['tier']['level'])->toBe('careful')
        ->and(reviewRowReasons())->toBe(['must_fix']);
});

it('is careful while a teammate asks for changes, also before Yak reviewed', function (): void {
    $this->holder->update(['pull_request_reviews' => ['sam-dev' => ['state' => 'changes_requested', 'commitSha' => 'head-2']]]);
    expect(reviewRow()['tier']['level'])->toBe('careful')
        ->and(reviewRowReasons())->toBe(['changes_requested']);

    reviewRowsReview();
    expect(reviewRowReasons())->toBe(['changes_requested']);
});

it('reads teammates from stored reviews and open threads, and never lets a comment replace a verdict', function (): void {
    PrTeammateReviewThread::factory()->create(['pr_url' => REVIEW_ROWS_URL, 'repo' => 'acme/widgets', 'author_login' => 'robin', 'is_resolved' => false]);
    expect(reviewRow()['teammates'])->toBe([['login' => 'robin', 'state' => 'commented', 'openThreads' => 1]]);

    foreach ([['sam-dev', 'changes_requested'], ['sam-dev', 'commented'], ['kim', 'dismissed'], ['lee', 'approved']] as $index => [$login, $state]) {
        PrTeammateReview::factory()->create(['pr_url' => REVIEW_ROWS_URL, 'repo' => 'acme/widgets', 'github_review_id' => $index + 1, 'author_login' => $login, 'state' => $state]);
    }

    expect(reviewRow()['teammates'])->toBe([
        ['login' => 'lee', 'state' => 'approved', 'openThreads' => 0],
        ['login' => 'robin', 'state' => 'commented', 'openThreads' => 1],
        ['login' => 'sam-dev', 'state' => 'changes_requested', 'openThreads' => 0],
    ]);
});

it('lists each teammate once with their verdict, the requested reviewers and the open threads', function (): void {
    $this->holder->update([
        'pull_request_reviews' => [
            'sam-dev' => ['state' => 'changes_requested', 'commitSha' => 'head-2'],
            'kim' => ['state' => 'approved', 'commitSha' => 'head-2'],
            'lee' => ['state' => 'dismissed', 'commitSha' => 'head-1'],
        ],
        'pull_request_requested_reviewers' => ['robin', 'kim'],
    ]);
    foreach ([['sam-dev', false], ['Sam-Dev', false], ['sam-dev', true], ['kim', false]] as $index => [$author, $isResolved]) {
        PrTeammateReviewThread::factory()->create(['pr_url' => REVIEW_ROWS_URL, 'repo' => 'acme/widgets', 'github_thread_id' => "T{$index}", 'author_login' => $author, 'is_resolved' => $isResolved]);
    }

    expect(reviewRow()['teammates'])->toBe([
        ['login' => 'kim', 'state' => 'approved', 'openThreads' => 1],
        ['login' => 'robin', 'state' => 'requested', 'openThreads' => 0],
        ['login' => 'sam-dev', 'state' => 'changes_requested', 'openThreads' => 2],
    ]);
});

it('returns one row for each pull request of the thread and its sub-threads, and none of others', function (): void {
    $child = Thread::factory()->child($this->thread)->create();
    ThreadRepository::factory()->withPullRequest(43)->create(['thread_id' => $child->id]);
    ThreadRepository::factory()->context()->withPullRequest(5)->create(['thread_id' => $this->thread->id, 'repo' => 'acme/other']);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/no-pr']);
    ThreadRepository::factory()->withPullRequest(50)->create();

    $rows = app(ThreadReviews::class)->forThread($this->thread);

    expect(array_column(array_column($rows, 'pullRequest'), 'number'))->toBe([42, 43])
        ->and(array_column($rows, 'threadId'))->toBe([$this->thread->id, $child->id]);
});

it('is primary for the thread that owns the pull request, never for a guest thread', function (): void {
    expect(reviewRow()['isPrimary'])->toBeTrue();

    $elsewhere = YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, 'pr_url' => REVIEW_ROWS_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets']);
    expect(reviewRow()['isPrimary'])->toBeFalse();
    $elsewhere->delete();

    $own = YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => REVIEW_ROWS_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets']);
    expect(reviewRow()['isPrimary'])->toBeTrue();

    $own->forceFill(['targets_external_pr' => true])->save();
    expect(reviewRow()['isPrimary'])->toBeFalse();

    $child = Thread::factory()->child($this->thread)->create();
    $this->holder->update(['thread_id' => $child->id]);
    $own->forceFill(['targets_external_pr' => false, 'thread_id' => $child->id])->save();
    expect(reviewRow()['isPrimary'])->toBeTrue();
});

it('gives a shared pull request with no recorded owner to the first open holder that is not a guest', function (): void {
    $other = Thread::factory()->create();
    ThreadRepository::factory()->withPullRequest(42)->create(['thread_id' => $other->id]);

    expect(reviewRow()['isPrimary'])->toBeTrue()
        ->and(reviewRow($other)['isPrimary'])->toBeFalse();

    $this->thread->update(['status' => ThreadStatus::Closed]);
    expect(reviewRow($this->thread->fresh())['isPrimary'])->toBeFalse()
        ->and(reviewRow($other)['isPrimary'])->toBeTrue();

    $this->thread->update(['status' => ThreadStatus::Open]);
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => REVIEW_ROWS_URL, 'mode' => TaskMode::Fix, 'repo' => 'acme/widgets', 'targets_external_pr' => true]);
    expect(reviewRow($this->thread->fresh())['isPrimary'])->toBeFalse()
        ->and(reviewRow($other)['isPrimary'])->toBeTrue();
});

it('builds the rows from the database alone, in a fixed number of queries', function (): void {
    Http::fake();
    reviewRowsFinding(reviewRowsReview());
    $this->holder->update(['pull_request_reviews' => ['kim' => ['state' => 'approved', 'commitSha' => 'x']]]);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    app(ThreadReviews::class)->forThread($this->thread);
    $withOne = $queries;

    foreach ([43, 44] as $number) {
        ThreadRepository::factory()->withPullRequest($number)->create(['thread_id' => $this->thread->id, 'repo' => "acme/service-{$number}"]);
        $url = "https://github.com/acme/service-{$number}/pull/{$number}";
        reviewRowsFinding(reviewRowsReview(['pr_url' => $url, 'repo' => "acme/service-{$number}", 'pr_number' => $number]), ['pr_url' => $url]);
    }
    $queries = 0;

    expect(app(ThreadReviews::class)->forThread($this->thread))->toHaveCount(3)
        ->and($queries)->toBe($withOne);
    Http::assertNothingSent();
});

it('offers no reviewer when only the owner or people who cannot see the thread could be asked', function (): void {
    $owner = User::factory()->create(['github_login' => 'owner']);
    $other = User::factory()->create(['github_login' => 'other']);
    $this->thread->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    reviewRowsReview();
    $this->holder->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_review_decision' => 'none']);
    $canAssign = fn (): bool => ReviewStatusData::for($this->holder->fresh())['people']['canAssign'];

    expect($canAssign())->toBeFalse();

    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $other->id]);

    expect($canAssign())->toBeTrue();
});
