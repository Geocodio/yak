<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteRead;
use Tests\Support\SavedPage;

/*
 * The thread pages whose Reviews group, review glyph and review entries the page tests (tests/Pages) open.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'is_active' => true, 'pr_review_enabled' => true]);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'title' => 'Export usage as CSV', 'repo' => 'acme/app']);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'description' => 'Export usage as CSV', 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214']);
    $this->actingAs($this->jane);
});

/** @param array<string, mixed> $attributes */
function reviewedPullRequest(Thread $thread, int $number = 214, array $attributes = []): ThreadRepository
{
    return ThreadRepository::factory()->for($thread)->changes()->withPullRequest($number)->create([
        'repo' => 'acme/app', 'pull_request_url' => "https://github.com/acme/app/pull/{$number}", 'branch' => "yak/export-usage-{$number}", 'pull_request_title' => 'Export usage as CSV', 'pull_request_head_sha' => 'a41c9e2000000000000000000000000000000000',
        'ci_status' => 'passing', 'pull_request_author_login' => 'jane', 'pull_request_opened_by_yak' => true, ...$attributes,
    ]);
}

/** @param array<string, mixed> $attributes */
function reviewOfPullRequest(int $number = 214, array $attributes = []): PrReview
{
    return PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => "https://github.com/acme/app/pull/{$number}", 'status' => TaskStatus::Success])->id,
        'repo' => 'acme/app', 'pr_number' => $number, 'pr_url' => "https://github.com/acme/app/pull/{$number}", 'github_review_id' => 4401, 'commit_sha_reviewed' => 'a41c9e2000000000000000000000000000000000',
        'verdict' => 'Request changes', 'summary' => "The export is correct for small accounts.\n\n- Check the route policy first.\n- The two-year case needs a streamed response.", 'submitted_at' => now(),
        'risk_assessment' => ['risk' => 'high'], 'pipeline' => ['decision' => ['ran' => true]], ...$attributes,
    ]);
}

/** @param array<string, mixed> $attributes */
function findingOfReview(PrReview $review, string $severity, string $file, int $line, string $body, array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'repo' => 'acme/app', 'pr_number' => $review->pr_number, 'pr_url' => $review->pr_url, 'severity' => $severity, 'file_path' => $file, 'line_number' => $line, 'body' => $body, ...$attributes]);
}

function teammatesOfPullRequest(int $number = 214): void
{
    $url = "https://github.com/acme/app/pull/{$number}";
    PrTeammateReview::factory()->create(['pr_url' => $url, 'repo' => 'acme/app', 'pr_number' => $number, 'author_login' => 'priya-shah', 'state' => 'changes_requested']);
    PrTeammateReviewThread::factory()->create(['pr_url' => $url, 'repo' => 'acme/app', 'pr_number' => $number, 'author_login' => 'priya-shah', 'is_resolved' => false]);
    ThreadRepository::query()->where('pull_request_url', $url)->update(['pull_request_requested_reviewers' => ['sam-lee']]);
}

it('saves a thread whose deep review is running, with teammates and findings', function (): void {
    reviewedPullRequest($this->thread);
    $review = reviewOfPullRequest(214, ['deep_review' => ['status' => 'running'], 'pipeline' => ['decision' => ['ran' => true], 'deep' => ['prove' => ['candidates' => [
        ['n' => 1, 'outcome' => 'reproduced'], ['n' => 2, 'outcome' => 'traced'], ['n' => 3, 'outcome' => null], ['n' => 4, 'outcome' => null], ['n' => 5, 'outcome' => null], ['n' => 6, 'outcome' => null],
    ]]]]]);
    findingOfReview($review, 'must_fix', 'app/Http/Controllers/UsageExportController.php', 41, 'Export loads every `usage_days` row into memory; a two-year account runs out of memory.', ['proof_status' => 'reproduced']);
    findingOfReview($review, 'must_fix', 'routes/web.php', 212, 'The route has no `can:view,team`: any signed-in user can export another team\'s usage by id.', ['proof_status' => 'traced']);
    findingOfReview($review, 'should_fix', 'resources/js/pages/Usage/Index.tsx', 88, 'Export stays enabled while the download runs; a double click starts two exports.');
    findingOfReview($review, 'consider', 'app/Exports/UsageCsv.php', 19, 'Name the file after the team and the date range.');
    findingOfReview($review, 'consider', 'app/Exports/UsageCsv.php', 30, 'Use the shared header list.');
    teammatesOfPullRequest();

    SavedPage::thread('thread/reviews/deep-running', $this->thread);
});

it('saves a thread whose review stopped on the usage limit', function (): void {
    reviewedPullRequest($this->thread);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHours(2), 'stop_summary' => 'Usage limit.']);

    SavedPage::thread('thread/reviews/failed-usage-limit', $this->thread);
});

it('saves a thread whose review failed on a timeout', function (): void {
    reviewedPullRequest($this->thread);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::Timeout, 'stop_summary' => 'The run timed out.']);

    SavedPage::thread('thread/reviews/failed-timeout', $this->thread);
});

it('saves a thread whose reviewed pull request has new commits', function (): void {
    reviewedPullRequest($this->thread, 214, ['pull_request_head_sha' => 'b72d4f1000000000000000000000000000000000']);
    $review = reviewOfPullRequest(214, ['verdict' => 'Approve with suggestions', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]]]);
    findingOfReview($review, 'should_fix', 'app/Exports/UsageCsv.php', 19, 'Name the file after the team.');

    SavedPage::thread('thread/reviews/stale', $this->thread);
});

it('saves a thread with a posted review: findings, notes and a link to GitHub', function (): void {
    reviewedPullRequest($this->thread);
    $review = reviewOfPullRequest();
    findingOfReview($review, 'must_fix', 'app/Http/Controllers/UsageExportController.php', 41, '**Must fix.** Export loads every `usage_days` row into memory. A two-year account runs out of memory.', ['proof_status' => 'reproduced']);
    findingOfReview($review, 'must_fix', 'routes/web.php', 212, 'The route has no `can:view,team` check.', ['proof_status' => 'traced']);
    findingOfReview($review, 'should_fix', 'resources/js/pages/Usage/Index.tsx', 88, 'Export stays enabled while the download runs.');
    findingOfReview($review, 'consider', 'app/Exports/UsageCsv.php', 19, 'Name the file after the team and the date range.');
    findingOfReview($review, 'consider', 'app/Exports/UsageCsv.php', 30, 'Use the shared header list.');

    SavedPage::thread('thread/reviews/result-card', $this->thread);
});

it('saves a thread with a finished deep review, a stopped deep review and commits after it', function (): void {
    reviewedPullRequest($this->thread, 214, ['pull_request_head_sha' => 'b72d4f1000000000000000000000000000000000']);
    $review = reviewOfPullRequest(214, ['deep_review' => ['status' => 'done'], 'pipeline' => ['decision' => ['ran' => true], 'deep' => ['finished_at' => now()->addMinutes(4)->toIso8601String()]]]);
    findingOfReview($review, 'should_fix', 'app/Exports/UsageCsv.php', 19, 'Name the file after the team.', ['finding_number' => 1, 'resolution_status' => 'withdrawn']);
    findingOfReview($review, 'must_fix', 'routes/web.php', 212, 'The route has no `can:view,team` check.', ['source' => 'deep', 'proof_status' => 'reproduced']);

    SavedPage::thread('thread/reviews/deep-finished', $this->thread);
});

it('saves a thread whose deep review did not finish', function (): void {
    reviewedPullRequest($this->thread);
    reviewOfPullRequest(214, ['deep_review' => ['status' => 'failed', 'failure_kind' => 'usage_limit', 'failure' => 'Limit.']]);

    SavedPage::thread('thread/reviews/deep-failed', $this->thread);
});

it('saves a thread with three pull requests in different states', function (): void {
    reviewedPullRequest($this->thread);
    reviewOfPullRequest(214);
    $second = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'created_by_user_id' => $this->jane->id, 'repo' => 'acme/mobile']);
    $third = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'created_by_user_id' => $this->jane->id, 'repo' => 'acme/website']);
    Repository::factory()->create(['slug' => 'acme/mobile', 'github_full_name' => 'acme/mobile', 'is_active' => true, 'pr_review_enabled' => true]);
    Repository::factory()->create(['slug' => 'acme/website', 'github_full_name' => 'acme/website', 'is_active' => true, 'pr_review_enabled' => true]);
    ThreadRepository::factory()->for($second)->changes()->withPullRequest(41)->create(['repo' => 'acme/mobile', 'pull_request_url' => 'https://github.com/acme/mobile/pull/41', 'pull_request_title' => 'Mobile export']);
    ThreadRepository::factory()->for($third)->changes()->withPullRequest(77)->create(['repo' => 'acme/website', 'pull_request_url' => 'https://github.com/acme/website/pull/77', 'pull_request_title' => 'Website export']);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/website', 'pr_url' => 'https://github.com/acme/website/pull/77', 'status' => TaskStatus::Running, 'started_at' => now()->subMinutes(3)]);

    SavedPage::thread('thread/reviews/several', $this->thread);
});

/** A patch of `lines` context lines with `new` replacing `old` at the middle: old line `$at` is the one that changes. */
function reviewCodePatch(int $at, string $old, string $new): string
{
    return implode("\n", ['@@ -' . ($at - 2) . ',5 +' . ($at - 2) . ',5 @@', ' // before one', ' // before two', "-{$old}", "+{$new}", ' // after one', ' // after two', '']);
}

it('saves a thread whose review findings sit in code, with the diff, the findings and the commits since the review', function (): void {
    config()->set('yak.channels.github.installation_id', 99999);
    $head = '9f3c1d0000000000000000000000000000000000';
    $reviewed = 'a41c9e2000000000000000000000000000000000';
    reviewedPullRequest($this->thread, 214, ['pull_request_head_sha' => $head]);
    $review = reviewOfPullRequest(214, ['deep_review' => ['status' => 'done'], 'pipeline' => ['decision' => ['ran' => true], 'deep' => ['finished_at' => now()->addMinutes(4)->toIso8601String()]]]);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => 5101, 'thumbs_up' => 1]);
    findingOfReview($review, 'must_fix', 'app/Http/Controllers/UsageExportController.php', 41, "**Memory.** Export loads every `usage_days` row into memory.\n\n```suggestion\nforeach (\$query->lazy() as \$row) {\n```", ['proof_status' => 'traced', 'pr_review_comment_id' => $comment->id, 'placement' => 'inline']);
    $candidate = PrReviewCandidate::factory()->reproduced()->create(['pr_review_id' => $review->id, 'evidence' => 'The route skips the team policy.', 'proof_script_path' => 'tests/Proof/ExportPolicyTest.php', 'suggestion' => "```original\nRoute::get('/export', ExportController::class);\n```\n\n```suggestion\nRoute::get('/export', ExportController::class)->can('view', 'team');\n```"]);
    findingOfReview($review, 'must_fix', 'routes/web.php', 212, 'The route has no `can:view,team` check.', ['source' => 'deep', 'proof_status' => 'reproduced', 'pr_review_candidate_id' => $candidate->id]);
    findingOfReview($review, 'should_fix', 'resources/js/pages/Usage/Index.tsx', 88, 'Export stays enabled while the download runs.');
    findingOfReview($review, 'consider', 'app/Exports/UsageCsv.php', 19, 'Name the file after the team and the date range.');
    PrTeammateReviewThread::factory()->create(['pr_url' => 'https://github.com/acme/app/pull/214', 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'file_path' => 'routes/web.php', 'line_number' => 212, 'comments' => [['id' => 9001, 'author' => 'priya-shah', 'body' => 'Can we gate this on the team policy?', 'url' => null, 'createdAt' => now()->toIso8601String()]]]);

    $diff = ThreadDiff::factory()->for($this->thread)->create(['files_count' => 3, 'additions' => 3, 'deletions' => 3]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'app/Http/Controllers/UsageExportController.php', 'additions' => 1, 'deletions' => 1, 'patch' => reviewCodePatch(41, '$rows = UsageDay::all();', '$rows = UsageDay::query();')]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'routes/web.php', 'additions' => 1, 'deletions' => 1, 'patch' => reviewCodePatch(212, "Route::get('/export', ExportController::class);", "Route::get('/export', ExportController::class)->name('export');")]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'resources/js/pages/Usage/Index.tsx', 'additions' => 1, 'deletions' => 1, 'patch' => reviewCodePatch(10, 'const a = 1;', 'const a = 2;')]);
    $patches = $diff->files()->get()->map(fn (ThreadDiffFile $file): string => route('threads.diff.files.show', [$this->thread, $file]))->all();

    RemoteRead::put("review-range:acme/app:{$reviewed}:{$head}", [
        'from' => $reviewed,
        'to' => $head,
        'commits' => [
            ['sha' => 'c3d4e5f000000000000000000000000000000000', 'message' => 'Stream the export instead of loading it', 'author' => 'jane', 'at' => now()->subHour()->toIso8601String()],
            ['sha' => $head, 'message' => 'Name the export route', 'author' => 'jane', 'at' => now()->subMinutes(20)->toIso8601String()],
        ],
        'files' => [
            ['path' => 'app/Http/Controllers/UsageExportController.php', 'oldPath' => null, 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => reviewCodePatch(41, '$rows = UsageDay::all();', '$rows = UsageDay::query();')],
            ['path' => 'routes/web.php', 'oldPath' => null, 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => reviewCodePatch(20, 'Route::get(\'/a\');', 'Route::get(\'/b\');')],
            ['path' => 'app/Exports/StreamedUsageCsv.php', 'oldPath' => null, 'status' => 'added', 'additions' => 2, 'deletions' => 0, 'patch' => "@@ -0,0 +1,2 @@\n+<?php\n+class StreamedUsageCsv {}\n"],
        ],
        'isTruncated' => false,
    ]);

    SavedPage::thread('thread/reviews/code-context', $this->thread, [
        ...$patches,
        '/threads/thread01/reviews/214/findings' => route('threads.reviews.findings', [$this->thread, 214, 'repo' => 'acme/app']),
        '/threads/thread01/reviews/214/range' => route('threads.reviews.range', [$this->thread, 214, 'repo' => 'acme/app']),
    ]);
});
