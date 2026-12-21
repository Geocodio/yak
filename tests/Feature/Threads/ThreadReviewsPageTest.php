<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\ThreadReviewsData;
use App\Jobs\RecordThreadStatesJob;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReview;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

const REVIEWS_PAGE_PR_URL = 'https://github.com/acme/widgets/pull/42';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true, 'is_active' => true]);
    $this->viewer = User::factory()->create();
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->viewer->id]);
    $this->holder = ThreadRepository::factory()->create([
        'thread_id' => $this->thread->id,
        'repo' => 'acme/widgets',
        'pull_request_number' => 42,
        'pull_request_url' => REVIEWS_PAGE_PR_URL,
        'pull_request_title' => 'Export usage as CSV',
        'pull_request_state' => 'open',
        'pull_request_head_sha' => 'head-2',
    ]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function reviewsPageTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + ['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_url' => REVIEWS_PAGE_PR_URL, 'status' => TaskStatus::Success]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function reviewsPageReview(array $attributes = []): PrReview
{
    return PrReview::factory()->create($attributes + [
        'yak_task_id' => reviewsPageTask()->id,
        'repo' => 'acme/widgets',
        'pr_number' => 42,
        'pr_url' => REVIEWS_PAGE_PR_URL,
        'commit_sha_reviewed' => 'head-2',
        'verdict' => 'Request changes',
        'summary' => 'Check the export path **first**.',
        'risk_assessment' => ['risk' => 'low'],
        'pipeline' => ['decision' => ['ran' => false, 'skip' => 'no_trigger']],
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function reviewsPageFinding(PrReview $review, array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create($attributes + ['pr_review_id' => $review->id, 'pr_url' => REVIEWS_PAGE_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42]);
}

/**
 * @return array<string, mixed>
 */
function reviewsPageProps(): array
{
    return ThreadReviewsData::for(test()->thread, test()->viewer);
}

/**
 * @return array<string, mixed>
 */
function reviewsPageStatus(): array
{
    $status = reviewsPageProps()['pullRequests'];

    expect($status)->toHaveCount(1);

    return $status[0];
}

it('sends the reviews with the thread page and reads nothing from GitHub', function () {
    $review = reviewsPageReview();
    reviewsPageFinding($review, ['severity' => 'must_fix', 'file_path' => 'app/Http/Controllers/UsageExportController.php', 'line_number' => 41, 'body' => 'Export loads every `usage_days` row into memory. A two-year account runs out.', 'proof_status' => 'reproduced']);
    PrTeammateReview::factory()->create(['pr_url' => REVIEWS_PAGE_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'author_login' => 'priya-shah', 'state' => 'changes_requested']);

    $this->withoutVite()->actingAs($this->viewer)->get(route('threads.show', $this->thread))
        ->assertInertia(fn (Assert $page) => $page
            ->where('reviews.pullRequests.0.pullRequest.number', 42)
            ->where('reviews.pullRequests.0.pullRequest.title', 'Export usage as CSV')
            ->where('reviews.pullRequests.0.state', 'reviewed')
            ->where('reviews.pullRequests.0.counts.mustFix', 1)
            ->where('reviews.pullRequests.0.teammates.0.login', 'priya-shah')
            ->where('reviews.pullRequests.0.glyph', ['tone' => 'fail', 'mustFix' => 1, 'activity' => null])
            ->where('reviews.events.0.kind', 'review_posted')
            ->where('reviews.events.0.findings.0.proof', 'reproduced')
            ->where('reviews.events.0.findings.0.body', 'Export loads every `usage_days` row into memory.'));

    Http::assertNothingSent();
});

it('sends no reviews for a thread without a pull request', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => $this->viewer->id]);

    expect(ThreadReviewsData::for($thread, $this->viewer))->toBe(['pullRequests' => [], 'events' => []]);
});

it('says off with a link to the repository review settings', function () {
    $this->repository->update(['pr_review_enabled' => false]);

    $status = reviewsPageStatus();

    expect($status)->toMatchArray(['state' => 'off', 'glyph' => null])
        ->and($status['settingsUrl'])->toBe(route('repos.settings.show', ['repository' => $this->repository, 'section' => 'review']));
});

it('says skipped with the reason, none and queued', function () {
    PrReviewSkip::factory()->create(['pr_url' => REVIEWS_PAGE_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => 'draft', 'reason' => 'draft PR']);
    expect(reviewsPageStatus())->toMatchArray(['state' => 'skipped', 'skip' => ['code' => 'draft', 'reason' => 'draft PR']]);

    PrReviewSkip::query()->delete();
    expect(reviewsPageStatus())->toMatchArray(['state' => 'none', 'glyph' => null]);

    reviewsPageTask(['status' => TaskStatus::Pending]);
    expect(reviewsPageStatus())->toMatchArray(['state' => 'queued', 'glyph' => null, 'startedAt' => null]);
});

it('says reviewing with when it started, and a spinner glyph', function () {
    $this->travelTo('2026-12-17 10:00:00');
    reviewsPageTask(['status' => TaskStatus::Running, 'started_at' => now()->subMinutes(2)]);

    expect(reviewsPageStatus())->toMatchArray(['state' => 'reviewing', 'startedAt' => now()->subMinutes(2)->toIso8601String(), 'glyph' => ['tone' => null, 'mustFix' => 0, 'activity' => 'running']]);
});

it('says how far the deep review has got, and keeps the verdict chip beside the spinner', function () {
    $review = reviewsPageReview(['deep_review' => ['status' => 'running'], 'pipeline' => ['deep' => ['prove' => ['candidates' => [['n' => 1, 'outcome' => 'reproduced'], ['n' => 2, 'outcome' => null], ['n' => 3, 'outcome' => null]]]]]]);
    reviewsPageFinding($review, ['severity' => 'must_fix']);

    expect(reviewsPageStatus())->toMatchArray([
        'state' => 'deep_running',
        'deep' => ['state' => 'running', 'heldUntil' => null, 'percent' => null, 'done' => 1, 'total' => 3],
        'glyph' => ['tone' => 'fail', 'mustFix' => 1, 'activity' => 'running'],
    ]);
});

it('says the deep review is held until the account has room, with a clock glyph', function () {
    reviewsPageReview(['verdict' => 'Approve with suggestions', 'deep_review' => ['status' => 'pending', 'held' => ['until' => '2026-12-17T14:00:00+00:00', 'percent' => 91]]]);

    expect(reviewsPageStatus())->toMatchArray([
        'state' => 'deep_held',
        'deep' => ['state' => 'held', 'heldUntil' => '2026-12-17T14:00:00+00:00', 'percent' => 91, 'done' => null, 'total' => null],
        'glyph' => ['tone' => 'warn', 'mustFix' => 0, 'activity' => 'held'],
    ]);
});

it('tones the glyph by the verdict and the open findings', function (string $verdict, array $severities, string $tone) {
    $review = reviewsPageReview(['verdict' => $verdict]);

    foreach ($severities as $severity) {
        reviewsPageFinding($review, ['severity' => $severity]);
    }

    expect(reviewsPageStatus()['glyph']['tone'])->toBe($tone);
})->with([
    'must-fix' => ['Approve', ['must_fix'], 'fail'],
    'requested changes' => ['Request changes', [], 'fail'],
    'should-fix' => ['Approve', ['should_fix'], 'warn'],
    'suggestions' => ['Approve with suggestions', [], 'warn'],
    'clean' => ['Approve', ['consider'], 'ok'],
]);

it('says stale with the reviewed commit and a commits line in the history', function () {
    reviewsPageReview(['commit_sha_reviewed' => 'head-1']);

    $props = reviewsPageProps();

    expect($props['pullRequests'][0])->toMatchArray(['state' => 'stale', 'reviewedSha' => 'head-1', 'isBehindHead' => true])
        ->and(array_column($props['events'], 'kind'))->toBe(['review_posted', 'commits_after_review']);
});

it('says failed on the usage limit with the reset time, a limit glyph and a stopped line', function () {
    $resetsAt = now()->addHours(2);
    reviewsPageTask(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => $resetsAt, 'stop_summary' => 'Limit.']);

    $props = reviewsPageProps();

    expect($props['pullRequests'][0])->toMatchArray([
        'state' => 'failed',
        'failure' => ['kind' => 'usage_limit', 'resetsAt' => $resetsAt->toIso8601String(), 'message' => 'Limit.'],
        'glyph' => ['tone' => null, 'mustFix' => 0, 'activity' => 'limit'],
    ])
        ->and($props['pullRequests'][0]['runLogUrl'])->toBe(route('pr-reviews.for-pr', ['repoSlug' => 'acme/widgets', 'prNumber' => 42]))
        ->and($props['events'][0])->toMatchArray(['kind' => 'review_stopped', 'failure' => ['kind' => 'usage_limit', 'resetsAt' => $resetsAt->toIso8601String(), 'message' => 'Limit.']]);
});

it('says the deep review did not finish, with a stopped line and the fast review standing', function () {
    reviewsPageReview(['deep_review' => ['status' => 'failed', 'failure_kind' => 'timeout', 'failure' => 'Timed out.']]);

    $props = reviewsPageProps();

    expect($props['pullRequests'][0])->toMatchArray(['state' => 'deep_failed', 'failure' => ['kind' => 'timeout', 'resetsAt' => null, 'message' => 'Timed out.']])
        ->and(array_column($props['events'], 'kind'))->toBe(['review_posted', 'deep_stopped']);
});

it('builds the review result: the most severe open findings first, a summary, the commit and a GitHub link', function () {
    $review = reviewsPageReview(['github_review_id' => 987, 'submitted_at' => '2026-12-17 10:36:00']);
    reviewsPageFinding($review, ['severity' => 'consider', 'body' => 'Rename it.']);
    reviewsPageFinding($review, ['severity' => 'must_fix', 'body' => "**Must fix.** The route has no policy.\n```php\nRoute::get();\n```", 'proof_status' => 'traced']);
    reviewsPageFinding($review, ['severity' => 'should_fix', 'body' => 'Double click starts two exports. More text.']);
    reviewsPageFinding($review, ['severity' => 'should_fix', 'body' => 'Settled.', 'resolution_status' => 'fixed']);
    reviewsPageFinding($review, ['severity' => 'must_fix', 'body' => 'Never posted.', 'placement' => PrReviewFinding::PLACEMENT_CAPPED]);

    $event = reviewsPageProps()['events'][0];

    expect($event)->toMatchArray([
        'kind' => 'review_posted',
        'sha' => 'head-2',
        'isFollowUp' => false,
        'verdict' => 'Changes needed',
        'verdictTone' => 'fail',
        'githubUrl' => REVIEWS_PAGE_PR_URL . '#pullrequestreview-987',
        'totalFindings' => 4,
    ])
        ->and($event['summaryHtml'])->toContain('<strong>first</strong>')
        ->and(array_column($event['findings'], 'severity'))->toBe(['must_fix', 'should_fix', 'consider'])
        ->and(array_column($event['findings'], 'body'))->toBe(['The route has no policy.', 'Double click starts two exports.', 'Rename it.'])
        ->and($event['findings'][0])->toMatchArray(['proof' => 'traced', 'isQuestion' => false]);
});

it('builds a deep review finished event with what it added and withdrew', function () {
    $review = reviewsPageReview(['deep_review' => ['status' => 'done'], 'pipeline' => ['deep' => ['finished_at' => '2026-12-17T11:00:00+00:00']]]);
    reviewsPageFinding($review, ['source' => 'fast', 'finding_number' => 1, 'resolution_status' => 'withdrawn']);
    reviewsPageFinding($review, ['source' => 'deep', 'severity' => 'must_fix', 'proof_status' => 'reproduced', 'body' => 'Added by the deep review.']);

    $events = reviewsPageProps()['events'];
    $deep = collect($events)->firstWhere('kind', 'deep_finished');

    expect($deep)->toMatchArray(['added' => 1, 'withdrawn' => 1, 'at' => '2026-12-17T11:00:00+00:00'])
        ->and($deep['findings'])->toHaveCount(1)
        ->and($deep['findings'][0]['proof'])->toBe('reproduced');
});

it('marks a second round as a follow-up', function () {
    reviewsPageReview(['commit_sha_reviewed' => 'head-1']);
    reviewsPageReview();

    expect(array_column(array_filter(reviewsPageProps()['events'], fn (array $event): bool => $event['kind'] === 'review_posted'), 'isFollowUp'))->toBe([false, true]);
});

it('marks a full-scope round after a dismissed one as a follow-up', function () {
    reviewsPageReview(['commit_sha_reviewed' => 'head-1', 'dismissed_at' => now()]);
    reviewsPageReview(['review_scope' => 'full']);

    expect(array_column(array_filter(reviewsPageProps()['events'], fn (array $event): bool => $event['kind'] === 'review_posted'), 'isFollowUp'))->toBe([false, true]);
});

it('keeps a replaced round in the history with its counts, and says what the next one confirmed', function () {
    $first = reviewsPageReview(['commit_sha_reviewed' => 'head-1', 'dismissed_at' => now()]);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $first->id]);
    reviewsPageFinding($first, ['finding_number' => 1, 'severity' => 'must_fix', 'pr_review_comment_id' => $comment->id]);
    reviewsPageFinding($first, ['finding_number' => 2, 'severity' => 'should_fix']);
    $second = reviewsPageReview();
    $comment->update(['resolution_status' => 'fixed', 'resolved_in_review_id' => $second->id]);

    $posted = array_values(array_filter(reviewsPageProps()['events'], fn (array $event): bool => $event['kind'] === 'review_posted'));

    expect($posted[0])->toMatchArray(['round' => 1, 'confirmed' => 0, 'totalFindings' => 2, 'mustFix' => 1, 'findings' => []])
        ->and($posted[1])->toMatchArray(['round' => 2, 'confirmed' => 1, 'totalFindings' => 0]);
});

it('offers a review request only for the pull request task of the thread, to a signed-in viewer', function () {
    $this->thread->forceFill(['repo' => 'acme/widgets'])->save();
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/widgets', 'pr_url' => REVIEWS_PAGE_PR_URL]);

    expect(reviewsPageStatus()['canRequestReview'])->toBeTrue();

    expect(ThreadReviewsData::for($this->thread, null)['pullRequests'][0]['canRequestReview'])->toBeFalse();
});

it('gives each open pull request of the list a review glyph', function () {
    $review = reviewsPageReview();
    reviewsPageFinding($review, ['severity' => 'must_fix']);
    reviewsPageFinding($review, ['severity' => 'must_fix']);

    $row = collect(ThreadList::for($this->viewer, withSidebarExtras: true)['threads'])->firstWhere('id', $this->thread->public_id);

    expect($row)->not->toBeNull()
        ->and($row['pullRequests'][0]['review'])->toBe(['tone' => 'fail', 'mustFix' => 2, 'activity' => null]);

    Http::assertNothingSent();
});

it('bumps the page of every thread that holds the pull request, and of its main thread', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/widgets', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/widgets/pull/7', 'pull_request_state' => 'open']);
    $revision = fn (Thread $thread): int => (int) DB::table('threads')->where('id', $thread->id)->value('page_revision');
    $before = [$revision($this->thread), $revision($child)];

    ThreadPageRevision::bumpForPullRequest('https://github.com/acme/widgets/pull/7');

    expect([$revision($this->thread), $revision($child)])->toBe([$before[0] + 1, $before[1] + 1]);

    ThreadPageRevision::bumpForPullRequest('https://github.com/acme/widgets/pull/999');
    ThreadPageRevision::bumpForPullRequest(null);

    expect([$revision($this->thread), $revision($child)])->toBe([$before[0] + 1, $before[1] + 1]);
});

it('bumps the page when a review is queued, posted, deepened, settled, skipped or stopped', function () {
    Queue::fake([RecordThreadStatesJob::class]);
    $revision = fn (): int => (int) DB::table('threads')->where('id', $this->thread->id)->value('page_revision');
    $expectBump = function (Closure $change) use ($revision): void {
        $before = $revision();
        $change();
        expect($revision())->toBeGreaterThan($before);
    };

    $task = null;
    $expectBump(function () use (&$task) {
        $task = reviewsPageTask(['status' => TaskStatus::Pending]);
    });
    $expectBump(fn () => $task->update(['status' => TaskStatus::Running]));
    $expectBump(fn () => $task->update(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::Timeout]));

    $review = null;
    $expectBump(function () use (&$review) {
        $review = reviewsPageReview();
    });
    $expectBump(fn () => $review->update(['deep_review' => ['status' => 'running']]));

    $finding = reviewsPageFinding($review);
    $finding->update(['body' => 'Reworded.']);
    $expectBump(fn () => $finding->update(['resolution_status' => 'fixed']));
    $expectBump(fn () => PrReviewSkip::factory()->create(['pr_url' => REVIEWS_PAGE_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42]));
    $expectBump(fn () => $this->holder->update(['pull_request_head_sha' => 'head-3']));
});

it('does not bump the page for a review of a pull request no thread holds', function () {
    Queue::fake([RecordThreadStatesJob::class]);
    $before = (int) DB::table('threads')->where('id', $this->thread->id)->value('page_revision');

    PrReview::factory()->create(['pr_url' => 'https://github.com/acme/widgets/pull/500', 'repo' => 'acme/widgets', 'pr_number' => 500]);

    expect((int) DB::table('threads')->where('id', $this->thread->id)->value('page_revision'))->toBe($before);
});

it('says Yak is reviewing in the pull request panel while a review is queued, running or in its deep pass', function (string $state) {
    match ($state) {
        'queued' => reviewsPageTask(['status' => TaskStatus::Pending]),
        'reviewing' => reviewsPageTask(['status' => TaskStatus::Running]),
        'deep_running' => reviewsPageReview(['deep_review' => ['status' => 'running']]),
        'deep_held' => reviewsPageReview(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]),
        'reviewed' => reviewsPageReview(),
        'failed' => reviewsPageTask(['status' => TaskStatus::Failed]),
    };

    $row = app(ThreadPullRequestsPanel::class)->build($this->thread, $this->viewer)['pullRequests'][0];

    expect($row['yakReview']['status'])->toBe(in_array($state, ['queued', 'reviewing', 'deep_running', 'deep_held'], true) ? 'running' : 'none');
})->with(['queued', 'reviewing', 'deep_running', 'deep_held', 'reviewed', 'failed']);

it('keeps the Yak review check out of the checks of the pull request panel', function () {
    $this->holder->update(['ci_status' => 'passing', 'ci_checks' => [['name' => 'tests', 'state' => 'passing'], ['name' => 'Yak review', 'state' => 'passing']]]);

    $ci = app(ThreadPullRequestsPanel::class)->build($this->thread, $this->viewer)['pullRequests'][0]['ci'];

    expect(array_column($ci['checks'], 'name'))->toBe(['tests'])
        ->and($ci['totalChecks'])->toBe(1);
});

it('leaves the review glyph out of the list rows of other readers', function () {
    reviewsPageFinding(reviewsPageReview(), ['severity' => 'must_fix']);

    $row = collect(ThreadList::for($this->viewer)['threads'])->firstWhere('id', $this->thread->public_id);

    expect($row['pullRequests'][0])->not->toHaveKey('review')
        ->and(ThreadList::rowFor($this->viewer, $this->thread)['pullRequests'][0])->not->toHaveKey('review');
});

it('words the verdict as people read it, and says approved only when Yak approved on GitHub', function (string $verdict, ?string $event, string $label) {
    reviewsPageReview(['verdict' => $verdict, 'risk_assessment' => ['risk' => 'low', 'event' => $event]]);

    $props = reviewsPageProps();

    expect($props['pullRequests'][0]['verdict'])->toBe($label)
        ->and($props['events'][0]['verdict'])->toBe($label);
})->with([
    'approve, commented' => ['Approve', 'COMMENT', 'Looks good'],
    'suggestions, commented' => ['Approve with suggestions', 'COMMENT', 'Looks good, with suggestions'],
    'changes, commented' => ['Request changes', 'COMMENT', 'Changes needed'],
    'approve, approved on GitHub' => ['Approve', 'APPROVE', 'Approved'],
    'changes, requested on GitHub' => ['Request changes', 'REQUEST_CHANGES', 'Changes requested'],
    'approve, before events were stored' => ['Approve', null, 'Looks good'],
]);

it('shows the viewer their own rating of a finding and whether it posts to GitHub', function () {
    $review = reviewsPageReview();
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id]);
    $inline = reviewsPageFinding($review, ['placement' => 'inline', 'pr_review_comment_id' => $comment->id, 'severity' => 'must_fix']);
    $nitpick = reviewsPageFinding($review, ['placement' => 'nitpick', 'severity' => 'consider']);
    PrReviewRating::factory()->down('noise')->create(['pr_review_finding_id' => $inline->id, 'user_id' => $this->viewer->id, 'github_status' => 'failed']);
    PrReviewRating::factory()->create(['pr_review_finding_id' => $nitpick->id]);
    $this->viewer->forceFill(['github_access_token' => 'ghu_x'])->save();

    $lines = collect(reviewsPageProps()['events'][0]['findings'])->keyBy('id');

    expect($lines[$inline->id]['rating'])->toBe(['value' => 'down', 'reason' => 'noise', 'note' => null, 'github' => 'failed', 'postsToGitHub' => true])
        ->and($lines[$nitpick->id]['rating'])->toBe(['value' => null, 'reason' => null, 'note' => null, 'github' => null, 'postsToGitHub' => false]);
});

it('says whether the pull request is open, a draft, merged or closed', function () {
    $this->freezeSecond();
    expect(reviewsPageStatus()['pullRequest'])->toMatchArray(['state' => 'open', 'isDraft' => false, 'closedAt' => null]);

    $this->holder->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    expect(reviewsPageStatus()['pullRequest'])->toMatchArray(['state' => 'merged', 'closedAt' => now()->toIso8601String()]);

    $this->holder->update(['pull_request_state' => 'open', 'pull_request_is_draft' => true, 'pull_request_closed_at' => null]);
    expect(reviewsPageStatus()['pullRequest'])->toMatchArray(['state' => 'open', 'isDraft' => true]);
});

it('offers to review a skipped pull request once only to a viewer with write access, never for a draft, and asks GitHub in a job', function () {
    Queue::fake();
    $this->viewer->update(['github_id' => 501, 'github_login' => 'jane']);
    PrReviewSkip::factory()->create(['pr_url' => REVIEWS_PAGE_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => 'fork', 'reason' => 'From a fork']);

    expect(reviewsPageStatus()['canReviewOnce'])->toBeFalse();
    Queue::assertPushed(RefreshRemoteReadJob::class);

    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->viewer), 'write');
    expect(reviewsPageStatus())->toMatchArray(['canReviewOnce' => true, 'reviewOnce' => null]);

    PrReviewSkip::query()->update(['code' => 'draft', 'reason' => 'Draft']);
    expect(reviewsPageStatus()['canReviewOnce'])->toBeFalse();

    PrReviewSkip::query()->update(['code' => 'fork', 'reason' => 'From a fork']);
    $this->holder->update(['pull_request_state' => 'merged']);
    expect(reviewsPageStatus()['canReviewOnce'])->toBeFalse();
    Http::assertNothingSent();
});

it('links Yak-authored pull requests skipped for self-review to the setting, for an admin only', function () {
    PrReviewSkip::factory()->create(['pr_url' => REVIEWS_PAGE_PR_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => 'yak_authored_self_review_off', 'reason' => 'Yak-authored, self-review off']);

    expect(reviewsPageStatus()['settingsUrl'])->toBeNull();

    $this->viewer->forceFill(['is_admin' => true])->save();
    expect(reviewsPageStatus()['settingsUrl'])->toBe(route('settings.limits'));
});
