<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadReviewsData;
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
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

const REVIEW_PAGE_URL = 'https://github.com/acme/widgets/pull/42';

beforeEach(function (): void {
    Queue::fake();
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true]);
    $this->viewer = User::factory()->create();
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->viewer->id]);
    $this->holder = ThreadRepository::factory()->withPullRequest(42)->create(['thread_id' => $this->thread->id, 'pull_request_title' => 'Export usage as CSV', 'pull_request_head_sha' => 'head-2']);
    $this->reviewTask = null;
});

/** @param  array<string, mixed>  $attributes */
function reviewPageTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + ['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_url' => REVIEW_PAGE_URL, 'status' => TaskStatus::Success]);
}

/** @param  array<string, mixed>  $attributes */
function reviewPageReview(array $attributes = []): PrReview
{
    test()->reviewTask ??= reviewPageTask();

    return PrReview::factory()->create($attributes + [
        'yak_task_id' => test()->reviewTask->id,
        'repo' => 'acme/widgets',
        'pr_number' => 42,
        'pr_url' => REVIEW_PAGE_URL,
        'commit_sha_reviewed' => 'head-2',
        'verdict' => 'Request changes',
        'summary' => 'Check the export path **first**.',
        'risk_assessment' => ['risk' => 'low'],
        'pipeline' => ['decision' => ['ran' => false, 'skip' => 'no_trigger']],
    ]);
}

/** @param  array<string, mixed>  $attributes */
function reviewPageFinding(PrReview $review, array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create($attributes + ['pr_review_id' => $review->id, 'pr_url' => REVIEW_PAGE_URL, 'repo' => 'acme/widgets']);
}

function reviewPageSkip(string $code, string $reason = 'Skipped.'): PrReviewSkip
{
    return PrReviewSkip::factory()->create(['pr_url' => REVIEW_PAGE_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'code' => $code, 'reason' => $reason]);
}

/** @return array<string, mixed> */
function reviewPageStatus(?User $viewer = null): array
{
    $status = ThreadReviewsData::for(test()->thread, $viewer ?? test()->viewer)['pullRequests'];

    expect($status)->toHaveCount(1);

    return $status[0];
}

/** @return list<array<string, mixed>> */
function reviewPageEvents(string $kind = ''): array
{
    $events = ThreadReviewsData::for(test()->thread, test()->viewer)['events'];

    return $kind === '' ? $events : array_values(array_filter($events, fn (array $event): bool => $event['kind'] === $kind));
}

it('sends the reviews with the thread page and a chip with the list, without reading GitHub', function (): void {
    $review = reviewPageReview();
    reviewPageFinding($review, ['severity' => 'must_fix', 'body' => 'Export loads every `usage_days` row into memory. A two-year account runs out.', 'proof_status' => 'reproduced']);
    reviewPageFinding($review, ['severity' => 'must_fix']);
    PrTeammateReview::factory()->create(['pr_url' => REVIEW_PAGE_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'author_login' => 'priya-shah', 'state' => 'changes_requested']);

    $this->withoutVite()->actingAs($this->viewer)->get(route('threads.show', $this->thread))
        ->assertInertia(fn (Assert $page) => $page
            ->where('reviews.pullRequests.0.pullRequest.number', 42)
            ->where('reviews.pullRequests.0.pullRequest.title', 'Export usage as CSV')
            ->where('reviews.pullRequests.0.state', 'reviewed')
            ->where('reviews.pullRequests.0.counts.mustFix', 2)
            ->where('reviews.pullRequests.0.teammates.0.login', 'priya-shah')
            ->where('reviews.pullRequests.0.glyph', ['tone' => 'fail', 'mustFix' => 2, 'activity' => null])
            ->where('reviews.events.0.kind', 'review_posted')
            ->where('reviews.events.0.findings.0.proof', 'reproduced')
            ->where('reviews.events.0.findings.0.body', 'Export loads every `usage_days` row into memory.'));

    $row = collect(ThreadList::for($this->viewer, withSidebarExtras: true)['threads'])->firstWhere('id', $this->thread->public_id);
    $plain = collect(ThreadList::for($this->viewer)['threads'])->firstWhere('id', $this->thread->public_id);

    expect($row['pullRequests'][0]['review'])->toBe(['tone' => 'fail', 'mustFix' => 2, 'activity' => null])
        ->and($plain['pullRequests'][0])->not->toHaveKey('review')
        ->and(ThreadList::rowFor($this->viewer, $this->thread)['pullRequests'][0])->not->toHaveKey('review');
});

it('says none, skipped, off, queued and reviewing before a review exists', function (): void {
    expect(ThreadReviewsData::for(Thread::factory()->create(), $this->viewer))->toBe(['pullRequests' => [], 'events' => []])
        ->and(reviewPageStatus())->toMatchArray(['state' => 'none', 'glyph' => null]);

    $skip = reviewPageSkip('draft', 'draft PR');
    expect(reviewPageStatus())->toMatchArray(['state' => 'skipped', 'skip' => ['code' => 'draft', 'reason' => 'draft PR']]);
    $skip->delete();

    $this->repository->update(['pr_review_enabled' => false]);
    expect(reviewPageStatus())->toMatchArray(['state' => 'off', 'glyph' => null, 'settingsUrl' => route('repos.settings.show', ['repository' => $this->repository, 'section' => 'review'])]);
    $this->repository->update(['pr_review_enabled' => true]);

    $task = reviewPageTask(['status' => TaskStatus::Pending]);
    expect(reviewPageStatus())->toMatchArray(['state' => 'queued', 'glyph' => null, 'startedAt' => null]);

    $task->update(['status' => TaskStatus::Running, 'started_at' => now()->subMinutes(2)]);
    expect(reviewPageStatus())->toMatchArray(['state' => 'reviewing', 'startedAt' => now()->subMinutes(2)->toIso8601String(), 'glyph' => ['tone' => null, 'mustFix' => 0, 'activity' => 'running']]);
});

it('says how far the deep review has got, or until when it is held, beside the verdict chip', function (): void {
    $review = reviewPageReview(['verdict' => 'Approve with suggestions', 'deep_review' => ['status' => 'running'], 'pipeline' => ['deep' => ['prove' => ['candidates' => [['n' => 1, 'outcome' => 'reproduced'], ['n' => 2, 'outcome' => null], ['n' => 3, 'outcome' => null]]]]]]);

    expect(reviewPageStatus())->toMatchArray([
        'state' => 'deep_running',
        'deep' => ['state' => 'running', 'heldUntil' => null, 'percent' => null, 'done' => 1, 'total' => 3],
        'glyph' => ['tone' => 'warn', 'mustFix' => 0, 'activity' => 'running'],
    ]);

    $review->update(['deep_review' => ['status' => 'pending', 'held' => ['until' => '2026-03-11T14:00:00+00:00', 'percent' => 91]], 'pipeline' => null]);

    expect(reviewPageStatus())->toMatchArray([
        'state' => 'deep_held',
        'deep' => ['state' => 'held', 'heldUntil' => '2026-03-11T14:00:00+00:00', 'percent' => 91, 'done' => null, 'total' => null],
        'glyph' => ['tone' => 'warn', 'mustFix' => 0, 'activity' => 'held'],
    ]);
});

it('adds a line to the history for commits after the review and for a deep review that stopped', function (): void {
    $review = reviewPageReview(['commit_sha_reviewed' => 'head-1']);

    expect(reviewPageStatus())->toMatchArray(['state' => 'stale', 'reviewedSha' => 'head-1', 'isBehindHead' => true])
        ->and(array_column(reviewPageEvents(), 'kind'))->toBe(['review_posted', 'commits_after_review']);

    $review->update(['commit_sha_reviewed' => 'head-2', 'deep_review' => ['status' => 'failed', 'failure_kind' => 'timeout', 'failure' => 'Timed out.']]);

    expect(reviewPageStatus())->toMatchArray(['state' => 'deep_failed', 'failure' => ['kind' => 'timeout', 'resetsAt' => null, 'message' => 'Timed out.']])
        ->and(array_column(reviewPageEvents(), 'kind'))->toBe(['review_posted', 'deep_stopped']);
});

it('says failed on the usage limit with the reset time, a limit glyph and a stopped line', function (): void {
    reviewPageTask(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHours(2), 'stop_summary' => 'Limit.']);
    $failure = ['kind' => 'usage_limit', 'resetsAt' => now()->addHours(2)->toIso8601String(), 'message' => 'Limit.'];

    expect(reviewPageStatus())->toMatchArray([
        'state' => 'failed',
        'failure' => $failure,
        'glyph' => ['tone' => null, 'mustFix' => 0, 'activity' => 'limit'],
        'runLogUrl' => route('pr-reviews.for-pr', ['repoSlug' => 'acme/widgets', 'prNumber' => 42]),
    ])
        ->and(reviewPageEvents()[0])->toMatchArray(['kind' => 'review_stopped', 'failure' => $failure]);
});

it('builds the review result with the most severe open findings first and the rating of the viewer', function (): void {
    $this->viewer->forceFill(['github_access_token' => 'ghu_x'])->save();
    $review = reviewPageReview(['github_review_id' => 987, 'risk_assessment' => ['risk' => 'low', 'event' => 'REQUEST_CHANGES']]);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id]);
    $nitpick = reviewPageFinding($review, ['severity' => 'consider', 'placement' => 'nitpick', 'body' => 'Rename it.']);
    $inline = reviewPageFinding($review, ['severity' => 'must_fix', 'placement' => 'inline', 'pr_review_comment_id' => $comment->id, 'body' => "**Must fix.** The route has no policy.\n```php\nRoute::get();\n```", 'proof_status' => 'traced']);
    reviewPageFinding($review, ['severity' => 'should_fix', 'body' => 'Double click starts two exports. More text.']);
    reviewPageFinding($review, ['severity' => 'should_fix', 'body' => 'Settled.', 'resolution_status' => 'fixed']);
    reviewPageFinding($review, ['severity' => 'must_fix', 'body' => 'Never posted.', 'placement' => PrReviewFinding::PLACEMENT_CAPPED]);
    PrReviewRating::factory()->down('noise')->create(['pr_review_finding_id' => $inline->id, 'user_id' => $this->viewer->id, 'github_status' => 'failed']);
    PrReviewRating::factory()->create(['pr_review_finding_id' => $nitpick->id]);

    $event = reviewPageEvents()[0];
    $lines = array_column($event['findings'], null, 'id');

    expect($event)->toMatchArray([
        'kind' => 'review_posted',
        'sha' => 'head-2',
        'isFollowUp' => false,
        'verdict' => 'Changes requested',
        'verdictTone' => 'fail',
        'githubUrl' => REVIEW_PAGE_URL . '#pullrequestreview-987',
        'totalFindings' => 4,
    ])
        ->and(reviewPageStatus()['verdict'])->toBe('Changes requested')
        ->and($event['summaryHtml'])->toContain('<strong>first</strong>')
        ->and(array_column($event['findings'], 'severity'))->toBe(['must_fix', 'should_fix', 'consider'])
        ->and(array_column($event['findings'], 'body'))->toBe(['The route has no policy.', 'Double click starts two exports.', 'Rename it.'])
        ->and($event['findings'][0])->toMatchArray(['proof' => 'traced', 'isQuestion' => false])
        ->and($lines[$inline->id]['rating'])->toBe(['value' => 'down', 'reason' => 'noise', 'note' => null, 'github' => 'failed', 'postsToGitHub' => true])
        ->and($lines[$nitpick->id]['rating'])->toBe(['value' => null, 'reason' => null, 'note' => null, 'github' => null, 'postsToGitHub' => false]);
});

it('builds a deep review finished event with what it added and withdrew', function (): void {
    $review = reviewPageReview(['deep_review' => ['status' => 'done'], 'pipeline' => ['deep' => ['finished_at' => '2026-03-11T11:00:00+00:00']]]);
    reviewPageFinding($review, ['source' => 'fast', 'resolution_status' => 'withdrawn']);
    reviewPageFinding($review, ['source' => 'deep', 'severity' => 'must_fix', 'proof_status' => 'reproduced']);

    $deep = reviewPageEvents('deep_finished')[0];

    expect($deep)->toMatchArray(['added' => 1, 'withdrawn' => 1, 'at' => '2026-03-11T11:00:00+00:00'])
        ->and($deep['findings'])->toHaveCount(1)
        ->and($deep['findings'][0]['proof'])->toBe('reproduced');
});

it('marks a second round as a follow-up and keeps a replaced round with its counts', function (): void {
    $first = reviewPageReview(['commit_sha_reviewed' => 'head-1']);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $first->id]);
    reviewPageFinding($first, ['severity' => 'must_fix', 'pr_review_comment_id' => $comment->id]);
    reviewPageFinding($first, ['severity' => 'should_fix']);
    $second = reviewPageReview();

    expect(array_column(reviewPageEvents('review_posted'), 'isFollowUp'))->toBe([false, true]);

    $first->update(['dismissed_at' => now()]);
    $comment->update(['resolution_status' => 'fixed', 'resolved_in_review_id' => $second->id]);
    $posted = reviewPageEvents('review_posted');

    expect(array_column($posted, 'isFollowUp'))->toBe([false, true])
        ->and($posted[0])->toMatchArray(['round' => 1, 'confirmed' => 0, 'totalFindings' => 2, 'mustFix' => 1, 'findings' => []])
        ->and($posted[1])->toMatchArray(['round' => 2, 'confirmed' => 1, 'totalFindings' => 0]);
});

it('offers no action to a person who cannot drive the thread', function (): void {
    $this->thread->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->viewer->id]);
    $this->viewer->forceFill(['github_id' => 501, 'github_login' => 'jane', 'github_linked_at' => now()])->save();
    $stranger = User::factory()->withGitHub(502, 'sam')->create();
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->viewer), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $stranger), 'write');
    YakTask::factory()->success()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/widgets', 'pr_url' => REVIEW_PAGE_URL]);
    $this->holder->update(['ci_status' => 'failing']);
    $skip = reviewPageSkip('fork');
    $offers = ['canRequestReview', 'canReviewOnce', 'canAskToFix'];

    foreach ($offers as $offer) {
        expect(reviewPageStatus()[$offer])->toBeTrue()
            ->and(reviewPageStatus($stranger)[$offer])->toBeFalse()
            ->and(ThreadReviewsData::for($this->thread, null)['pullRequests'][0][$offer])->toBeFalse();
    }

    $skip->delete();
    reviewPageReview(['deep_review' => ['status' => 'pending', 'held' => ['percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);

    expect(reviewPageStatus()['canResumeDeep'])->toBeTrue()
        ->and(reviewPageStatus($stranger)['canResumeDeep'])->toBeFalse()
        ->and(ThreadReviewsData::for($this->thread, null)['pullRequests'][0]['canResumeDeep'])->toBeFalse();

    $this->holder->update(['pull_request_state' => 'merged']);
    expect(reviewPageStatus()['canResumeDeep'])->toBeFalse();
});

it('offers to review a skipped pull request once only to a viewer with write access, never for a draft or an ended one', function (): void {
    $this->viewer->forceFill(['github_id' => 501, 'github_login' => 'jane', 'github_linked_at' => now()])->save();
    $skip = reviewPageSkip('fork');
    $key = GitHubWriteAccess::readKey($this->repository, $this->viewer);

    expect(reviewPageStatus()['canReviewOnce'])->toBeFalse();
    Queue::assertPushed(RefreshRemoteReadJob::class);

    RemoteRead::put($key, 'read');
    expect(reviewPageStatus()['canReviewOnce'])->toBeFalse();

    RemoteRead::put($key, 'write');
    expect(reviewPageStatus())->toMatchArray(['canReviewOnce' => true, 'reviewOnce' => null, 'canResumeDeep' => false]);

    $skip->update(['code' => 'draft']);
    expect(reviewPageStatus()['canReviewOnce'])->toBeFalse();

    $skip->update(['code' => 'fork']);
    $this->holder->update(['pull_request_state' => 'merged']);
    expect(reviewPageStatus()['canReviewOnce'])->toBeFalse();
});

it('offers to ask for a fix only for failing CI or conflicts on an open pull request of this thread', function (): void {
    $offers = fn (): bool => reviewPageStatus()['canAskToFix'];

    $this->holder->update(['ci_status' => 'passing']);
    expect($offers())->toBeFalse();

    $this->holder->update(['pull_request_mergeable_state' => 'dirty']);
    expect($offers())->toBeTrue();

    $this->holder->update(['pull_request_mergeable_state' => 'clean', 'ci_status' => 'failing']);
    expect($offers())->toBeTrue();

    $this->thread->update(['status' => ThreadStatus::Closed]);
    expect($offers())->toBeFalse();

    $this->thread->update(['status' => ThreadStatus::Open]);
    $this->holder->update(['thread_id' => Thread::factory()->child($this->thread)->create()->id]);
    expect($offers())->toBeFalse();
});

it('links a pull request skipped for self-review to the setting, for an admin only', function (): void {
    reviewPageSkip('yak_authored_self_review_off');

    expect(reviewPageStatus()['settingsUrl'])->toBeNull();

    $this->viewer->forceFill(['is_admin' => true])->save();
    expect(reviewPageStatus()['settingsUrl'])->toBe(route('settings.limits'));
});

it('says whether the pull request is open, a draft or merged', function (): void {
    expect(reviewPageStatus()['pullRequest'])->toMatchArray(['state' => 'open', 'isDraft' => false, 'closedAt' => null]);

    $this->holder->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    expect(reviewPageStatus()['pullRequest'])->toMatchArray(['state' => 'merged', 'closedAt' => now()->toIso8601String()]);

    $this->holder->update(['pull_request_state' => 'open', 'pull_request_is_draft' => true, 'pull_request_closed_at' => null]);
    expect(reviewPageStatus()['pullRequest'])->toMatchArray(['state' => 'open', 'isDraft' => true]);
});

it('bumps the page of every thread that holds the pull request, and of its main thread', function (): void {
    $child = Thread::factory()->child($this->thread)->create();
    ThreadRepository::factory()->withPullRequest(7)->create(['thread_id' => $child->id]);
    $revisions = fn (): array => [
        (int) DB::table('threads')->where('id', $this->thread->id)->value('page_revision'),
        (int) DB::table('threads')->where('id', $child->id)->value('page_revision'),
    ];
    [$main, $sub] = $revisions();

    ThreadPageRevision::bumpForPullRequest('https://github.com/acme/widgets/pull/7');
    ThreadPageRevision::bumpForPullRequest('https://github.com/acme/widgets/pull/999');
    ThreadPageRevision::bumpForPullRequest(null);
    PrReview::factory()->create(['yak_task_id' => reviewPageTask(['pr_url' => null])->id, 'pr_url' => 'https://github.com/acme/widgets/pull/500', 'repo' => 'acme/widgets', 'pr_number' => 500]);

    expect($revisions())->toBe([$main + 1, $sub + 1]);
});

it('bumps the page when a review is queued, posted, deepened, settled, skipped or stopped', function (): void {
    $revision = fn (): int => (int) DB::table('threads')->where('id', $this->thread->id)->value('page_revision');
    $expectBump = function (Closure $change) use ($revision): void {
        $before = $revision();
        $change();
        expect($revision())->toBeGreaterThan($before);
    };

    $task = null;
    $expectBump(function () use (&$task): void {
        $task = reviewPageTask(['status' => TaskStatus::Pending]);
    });
    $expectBump(fn () => $task->update(['status' => TaskStatus::Running]));
    $expectBump(fn () => $task->update(['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::Timeout]));

    // The review belongs to the task above, so that only the review itself can reload the page.
    $this->reviewTask = $task;
    $review = null;
    $expectBump(function () use (&$review): void {
        $review = reviewPageReview();
    });
    $expectBump(fn () => $review->update(['deep_review' => ['status' => 'running']]));

    $finding = reviewPageFinding($review);
    $before = $revision();
    $finding->update(['body' => 'Reworded.']);
    expect($revision())->toBe($before);

    $expectBump(fn () => $finding->update(['resolution_status' => 'fixed']));
    $expectBump(fn () => reviewPageSkip('fork'));
    $expectBump(fn () => $this->holder->update(['pull_request_head_sha' => 'head-3']));
});

it('says Yak is reviewing in the pull request panel while a review is queued, running or in its deep pass', function (): void {
    $this->holder->update(['ci_status' => 'passing', 'ci_checks' => [['name' => 'tests', 'state' => 'passing'], ['name' => 'Yak review', 'state' => 'passing']]]);
    $row = fn (): array => app(ThreadPullRequestsPanel::class)->build($this->thread, $this->viewer)['pullRequests'][0];
    $status = fn (): string => $row()['yakReview']['status'];

    expect(array_column($row()['ci']['checks'], 'name'))->toBe(['tests'])
        ->and($row()['ci']['totalChecks'])->toBe(1);

    $task = reviewPageTask(['status' => TaskStatus::Pending]);
    expect($status())->toBe('running');

    $task->update(['status' => TaskStatus::Running]);
    expect($status())->toBe('running');

    $task->update(['status' => TaskStatus::Failed]);
    expect($status())->toBe('none');

    $review = reviewPageReview(['deep_review' => ['status' => 'running']]);
    expect($status())->toBe('running');

    $review->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);
    expect($status())->toBe('running');

    $review->update(['deep_review' => null]);
    expect($status())->toBe('none');
});
