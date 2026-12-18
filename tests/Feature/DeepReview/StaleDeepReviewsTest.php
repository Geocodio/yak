<?php

use App\Actions\EnqueuePrReview;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\DeepReviewPlan;
use App\Enums\TaskMode;
use App\Jobs\FinishFirstReviewStatusJob;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\DeepReview\DeepReviewRunner;
use App\Services\DeepReview\StaleDeepReviews;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const STALE_PR_URL = 'https://github.com/acme/app/pull/7';

beforeEach(function () {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['slug' => 'app', 'github_full_name' => 'acme/app', 'pr_review_enabled' => true]);
});

function staleReview(string $sha, string $deepStatus, array $deep = []): PrReview
{
    $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'app', 'pr_url' => STALE_PR_URL, 'context' => json_encode(['review_check_run_id' => 77])]);

    return PrReview::factory()->create([
        'yak_task_id' => $task->id, 'repo' => 'acme/app', 'pr_number' => 7, 'pr_url' => STALE_PR_URL,
        'commit_sha_reviewed' => $sha, 'deep_review' => ['status' => $deepStatus, ...$deep],
    ]);
}

it('cancels a pending or held deep review of an older commit and completes its check as superseded', function (array $deep) {
    Queue::fake([FinishFirstReviewStatusJob::class]);
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([])]);
    $stale = staleReview('old', 'pending', $deep);

    expect(app(StaleDeepReviews::class)->cancelOlderThan(STALE_PR_URL, 'new'))->toBe(1);

    $stale->refresh();
    expect($stale->deep_review['status'])->toBe('cancelled')
        ->and($stale->deep_review['cancelled_reason'])->not->toBeEmpty()
        ->and($stale->deep_review['held'])->toBeNull();
    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/repos/acme/app/check-runs/77')
        && $request['conclusion'] === 'neutral'
        && $request['output']['title'] === 'Superseded by a newer review');
    Queue::assertPushed(FinishFirstReviewStatusJob::class, fn (FinishFirstReviewStatusJob $job): bool => $job->prReviewId === $stale->id && $job->state === 'failed');
})->with([
    'pending' => [[]],
    'held' => [['held' => ['account' => 'a', 'percent' => 90, 'until' => '2027-01-01T00:00:00+00:00']]],
]);

it('says on the first review that the cancelled deep review did not finish', function () {
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([])]);
    $stale = staleReview('old', 'cancelled', ['fast_github_review_id' => 7001, 'fast' => ['body' => 'First findings.']]);
    $stale->update(['repo' => 'app']);

    app()->call([new FinishFirstReviewStatusJob($stale->id, 'failed'), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/pulls/7/reviews/7001')
        && str_contains((string) $request['body'], 'did not finish')
        && str_ends_with((string) $request['body'], 'First findings.'));
});

it('leaves running, finished and same-commit deep reviews alone', function () {
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([])]);
    $running = staleReview('old', 'running');
    $done = staleReview('older', 'done');
    $sameCommit = staleReview('new', 'pending');

    expect(app(StaleDeepReviews::class)->cancelOlderThan(STALE_PR_URL, 'new'))->toBe(0);

    expect($running->refresh()->deep_review['status'])->toBe('running')
        ->and($done->refresh()->deep_review['status'])->toBe('done')
        ->and($sameCommit->refresh()->deep_review['status'])->toBe('pending');
    Http::assertNothingSent();
});

it('cancels a stale deep review when a newer round is enqueued', function () {
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([])]);
    $stale = staleReview('old', 'pending');
    $pullRequest = [
        'number' => 7, 'html_url' => STALE_PR_URL, 'title' => 'Change', 'user' => ['login' => 'dev'],
        'head' => ['sha' => 'new', 'ref' => 'feature'], 'base' => ['sha' => 'base', 'ref' => 'main'],
    ];
    app()->instance(EnqueuePrReview::class, $enqueue = new class extends EnqueuePrReview
    {
        public function originSkipReason(Repository $repository, array $pr): ?string
        {
            return null;
        }
    });

    $enqueue($this->repository, $pullRequest, 'full');

    expect($stale->refresh()->deep_review['status'])->toBe('cancelled');
});

it('hands what an earlier deep review proved to the next round as hints', function () {
    $old = staleReview('old', 'done');
    PrReviewCandidate::factory()->reproduced()->create(['pr_review_id' => $old->id, 'file_path' => 'app/A.php', 'line_number' => 4, 'claim' => 'Divides by zero.']);
    PrReviewCandidate::factory()->create(['pr_review_id' => $old->id, 'outcome' => 'traced', 'claim' => 'Leaks the handle.']);
    PrReviewCandidate::factory()->create(['pr_review_id' => $old->id, 'outcome' => 'unproven', 'claim' => 'Maybe slow.']);
    $current = staleReview('new', 'done');
    PrReviewCandidate::factory()->reproduced()->create(['pr_review_id' => $current->id, 'claim' => 'Same commit.']);

    $hints = app(StaleDeepReviews::class)->hints(STALE_PR_URL, 'new');

    expect(array_column($hints, 'claim'))->toBe(['Divides by zero.', 'Leaks the handle.'])
        ->and($hints[0])->toMatchArray(['file' => 'app/A.php', 'line' => 4, 'outcome' => 'reproduced']);

    $task = YakTask::factory()->create(['mode' => TaskMode::Review]);
    $context = [
        'prNumber' => 7, 'prTitle' => 't', 'prBody' => 'b', 'prAuthor' => 'm', 'baseBranch' => 'main', 'headBranch' => 'f',
        'diffSummary' => '', 'reviewScope' => 'full', 'changedFiles' => ['app/A.php'], 'repoAgentInstructions' => '',
        'pathExcludes' => [], 'linearTicket' => null, 'priorFindings' => [],
    ];

    expect(YakPromptBuilder::taskPrompt($task, $context + ['deepReviewHints' => $hints]))
        ->toContain('An earlier deep review proved these')->toContain('Divides by zero.')
        ->and(YakPromptBuilder::taskPrompt($task, $context))->not->toContain('An earlier deep review proved these');
});

it('never runs a deep review that a newer round cancelled', function () {
    $review = staleReview('old', 'cancelled');
    $agent = mock(AgentRunner::class);
    $agent->shouldNotReceive('run');

    app(DeepReviewRunner::class)->run(
        $review->task, $this->repository, $review, DeepReviewPlan::none(), 'container', [], [], $agent, 600, fn (): ?string => null, '', false,
    );

    expect($review->refresh()->deep_review['status'])->toBe('cancelled');
});
