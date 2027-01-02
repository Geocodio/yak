<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\GitHubInstallationToken;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const REVIEW_CODE_URL = 'https://github.com/acme/widgets/pull/42';

beforeEach(function (): void {
    config()->set('yak.channels.github.installation_id', 99999);
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true]);
    $this->user = User::factory()->create();
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->user->id, 'owner_user_id' => $this->user->id]);
    ThreadRepository::factory()->withPullRequest(42)->create(['thread_id' => $this->thread->id, 'pull_request_head_sha' => 'head-2']);
    $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_url' => REVIEW_CODE_URL, 'status' => TaskStatus::Success]);
    $this->review = PrReview::factory()->create(['yak_task_id' => $task->id, 'repo' => 'acme/widgets', 'pr_number' => 42, 'pr_url' => REVIEW_CODE_URL, 'commit_sha_reviewed' => 'head-1', 'github_review_id' => 4401, 'verdict' => 'Request changes']);
});

/** @param  array<string, mixed>  $attributes */
function reviewCodeFinding(array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create($attributes + ['pr_review_id' => test()->review->id, 'pr_url' => REVIEW_CODE_URL, 'repo' => 'acme/widgets', 'file_path' => 'app/Export.php', 'line_number' => 10]);
}

it('lists the findings that count for a pull request, settled ones too, with their proof, change and place on GitHub', function (): void {
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $this->review->id, 'github_comment_id' => 777, 'thumbs_up' => 2, 'thumbs_down' => 1]);
    $candidate = PrReviewCandidate::factory()->reproduced()->create(['pr_review_id' => $this->review->id, 'evidence' => 'Every row is loaded.', 'proof_script_path' => 'tests/proof/export.php', 'suggestion' => "```original\nrows()\n```\n\n```suggestion\nchunk()\n```"]);
    reviewCodeFinding(['source' => 'deep', 'severity' => 'must_fix', 'proof_status' => 'reproduced', 'placement' => 'inline', 'pr_review_comment_id' => $comment->id, 'pr_review_candidate_id' => $candidate->id, 'body' => "**Memory.** The export loads every row. It runs out of memory on big teams.\n\n```suggestion\nchunk()\n```", 'start_line' => 9]);
    reviewCodeFinding(['severity' => 'consider', 'file_path' => 'routes/web.php', 'line_number' => 5, 'placement' => 'capped', 'body' => 'Name it.']);
    reviewCodeFinding(['resolution_status' => 'fixed', 'file_path' => 'settled.php']);
    reviewCodeFinding(['severity' => 'consider', 'file_path' => 'app/Bold.php', 'body' => '**This export loads every single row into memory at once.** It runs out of memory.']);
    PrTeammateReviewThread::factory()->create(['pr_url' => REVIEW_CODE_URL, 'repo' => 'acme/widgets', 'pr_number' => 42, 'author_login' => 'priya', 'file_path' => 'app/Export.php', 'line_number' => 10, 'url' => REVIEW_CODE_URL . '#discussion_r9', 'comments' => [['id' => 9, 'author' => 'priya', 'body' => 'Agreed.', 'url' => null, 'createdAt' => '2026-03-02T09:00:00Z']]]);

    $findings = $this->actingAs($this->user)->getJson(route('threads.reviews.findings', [$this->thread, 42, 'repo' => 'acme/widgets']))->assertOk()->json('findings');
    $byFile = array_column($findings, null, 'file');

    expect($findings)->toHaveCount(4)
        ->and(array_keys($byFile))->toContain('settled.php')
        ->and($findings[0])->toMatchArray([
            'severity' => 'must_fix', 'source' => 'deep', 'proof' => 'reproduced', 'file' => 'app/Export.php', 'line' => 10, 'startLine' => 9,
            'evidence' => 'Every row is loaded.',
            'proofRun' => ['command' => 'php artisan test --filter=Example', 'output' => 'FAILED: expected 1, got 2', 'scriptPath' => 'tests/proof/export.php'],
            'change' => ['original' => ['rows()'], 'replacement' => ['chunk()']],
            'githubUrl' => REVIEW_CODE_URL . '#discussion_r777',
            'discussion' => ['thumbsUp' => 2, 'thumbsDown' => 1, 'threads' => [['login' => 'priya', 'isResolved' => false, 'url' => REVIEW_CODE_URL . '#discussion_r9', 'comments' => [['author' => 'priya', 'bodyHtml' => "<p>Agreed.</p>\n", 'createdAt' => '2026-03-02T09:00:00Z']]]]],
        ])
        ->and($findings[0]['bodyHtml'])->toContain('The export loads every row.')->not->toContain('chunk()')
        ->and($findings[0]['restHtml'])->toBe("<p>It runs out of memory on big teams.</p>\n")
        ->and($byFile['app/Bold.php']['restHtml'])->toBe("<p>It runs out of memory.</p>\n")
        ->and($byFile['routes/web.php'])->toMatchArray(['restHtml' => '', 'placement' => 'capped', 'githubUrl' => null, 'change' => null, 'proofRun' => null]);
});

it('reads a suggestion block from the posted body, and knows only the pull requests the thread holds', function (): void {
    reviewCodeFinding(['body' => "Use the helper.\n\n```suggestion\nhelper();\n```"]);
    $this->actingAs($this->user);

    $finding = $this->getJson(route('threads.reviews.findings', [$this->thread, 42]))->assertOk()->json('findings.0');

    expect($finding['change'])->toBe(['original' => [], 'replacement' => ['helper();']])
        ->and($finding['githubUrl'])->toBe(REVIEW_CODE_URL . '#pullrequestreview-4401');
    $this->getJson(route('threads.reviews.findings', [$this->thread, 43]))->assertNotFound();
    $this->getJson(route('threads.reviews.range', [$this->thread, 42, 'repo' => 'acme/other']))->assertNotFound();
});

it('answers a repo that is a list like a pull request the thread does not hold', function (string $route): void {
    $this->actingAs($this->user)->getJson(route($route, [$this->thread, 42, 'repo' => ['acme/widgets']]))->assertNotFound();
})->with(['threads.reviews.findings', 'threads.reviews.range']);

it('answers the range from the cache and fills it from the compare API in a job', function (): void {
    Queue::fake();
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Http::fake(['api.github.com/repos/acme/widgets/compare/head-1...head-2*' => Http::response([
        'commits' => [['sha' => 'head-2', 'author' => ['login' => 'jane'], 'commit' => ['message' => "Stream the export\n\nlong", 'author' => ['name' => 'Jane', 'date' => '2026-03-02T09:00:00Z']]]],
        'files' => [['filename' => 'app/Export.php', 'status' => 'modified', 'additions' => 3, 'deletions' => 1, 'patch' => "@@ -9,2 +9,4 @@\n a\n-b\n+c\n+d\n"]],
    ])]);
    $this->actingAs($this->user);
    $url = route('threads.reviews.range', [$this->thread, 42]);

    $this->review->update(['commit_sha_reviewed' => 'head-2']);
    $this->getJson($url)->assertOk()->assertJson(['state' => 'ready', 'data' => null]);
    Queue::assertNotPushed(RefreshRemoteReadJob::class);

    $this->review->update(['commit_sha_reviewed' => 'head-1']);
    $this->getJson($url)->assertOk()->assertJson(['state' => 'loading', 'data' => null]);
    Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->key === 'review-range:acme/widgets:head-1:head-2');
    Http::assertNothingSent();

    Queue::pushed(RefreshRemoteReadJob::class)->first()->handle();
    $data = $this->getJson($url)->assertOk()->assertJson(['state' => 'ready'])->json('data');

    expect($data)->toMatchArray(['from' => 'head-1', 'to' => 'head-2', 'isTruncated' => false])
        ->and($data['commits'])->toBe([['sha' => 'head-2', 'message' => 'Stream the export', 'author' => 'jane', 'at' => '2026-03-02T09:00:00Z']])
        ->and($data['files'][0])->toMatchArray(['path' => 'app/Export.php', 'oldPath' => null, 'additions' => 3, 'deletions' => 1]);
});
