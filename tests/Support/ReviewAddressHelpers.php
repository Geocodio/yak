<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;

/**
 * A thread of Jane Cooper's holding acme/app#214 with one posted Yak review.
 *
 * @param  array<string, mixed>  $repository
 * @return array{thread: Thread, jane: User, review: PrReview}
 */
function addressScenario(array $repository = []): array
{
    config()->set('yak.channels.github.installation_id', 42);
    $jane = User::factory()->create(['name' => 'Jane Cooper', 'github_login' => 'jane']);
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'is_active' => true, 'pr_review_enabled' => true, ...$repository]);
    $thread = Thread::factory()->create(['created_by_user_id' => $jane->id, 'repo' => 'acme/app', 'title' => 'Export usage as CSV']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214']);
    addressPullRequest($thread, 214);
    $review = addressReview(214);

    return ['thread' => $thread, 'jane' => $jane, 'review' => $review];
}

function addressPullRequest(Thread $thread, int $number, string $repo = 'acme/app'): ThreadRepository
{
    return ThreadRepository::factory()->for($thread)->changes()->withPullRequest($number)->create([
        'repo' => $repo, 'pull_request_url' => "https://github.com/{$repo}/pull/{$number}", 'branch' => "yak/fix-{$number}", 'pull_request_title' => 'Export usage as CSV',
        'pull_request_head_sha' => 'a41c9e2000000000000000000000000000000000', 'pull_request_opened_by_yak' => true,
    ]);
}

/** @param array<string, mixed> $attributes */
function addressReview(int $number, array $attributes = [], string $repo = 'acme/app'): PrReview
{
    return PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => $repo, 'pr_url' => "https://github.com/{$repo}/pull/{$number}", 'status' => TaskStatus::Success])->id,
        'repo' => $repo, 'pr_number' => $number, 'pr_url' => "https://github.com/{$repo}/pull/{$number}", 'commit_sha_reviewed' => 'a41c9e2000000000000000000000000000000000',
        'verdict' => 'Request changes', 'summary' => 'Two things to fix.', 'submitted_at' => now(), ...$attributes,
    ]);
}

/** @param array<string, mixed> $attributes */
function addressFinding(PrReview $review, string $severity = 'should_fix', array $attributes = [], ?int $githubCommentId = null): PrReviewFinding
{
    $comment = $githubCommentId === null ? null : PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => $githubCommentId, 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 3, 'severity' => $severity, 'body' => 'Stream the rows.']);

    return PrReviewFinding::factory()->create([
        'pr_review_id' => $review->id, 'pr_review_comment_id' => $comment?->id, 'repo' => $review->repo, 'pr_number' => $review->pr_number, 'pr_url' => $review->pr_url,
        'severity' => $severity, 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 3, 'body' => 'Export loads every row into memory.', ...$attributes,
    ]);
}

function reviewStep(string $itemKey): array
{
    return ['id' => 's1', 'pr' => null, 'header' => 'Name', 'itemKey' => $itemKey, 'findingId' => null, 'question' => 'Which name?', 'why' => null, 'multiSelect' => false, 'addedInVersion' => 1, 'options' => [], 'removedReason' => null, 'sentAt' => null, 'answer' => null];
}
