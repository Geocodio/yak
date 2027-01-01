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

const REVIEWS_G2_PR = 'https://github.com/acme/app/pull/7';

beforeEach(function () {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([])]);
    $this->repository = Repository::factory()->create(['slug' => 'app', 'github_full_name' => 'acme/app', 'pr_review_enabled' => true]);
});

function reviewsG2Review(string $sha, string $deepStatus, array $deep = []): PrReview
{
    $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'app', 'pr_url' => REVIEWS_G2_PR, 'context' => json_encode(['review_check_run_id' => 77])]);

    return PrReview::factory()->create([
        'yak_task_id' => $task->id, 'repo' => 'acme/app', 'pr_number' => 7, 'pr_url' => REVIEWS_G2_PR,
        'commit_sha_reviewed' => $sha, 'deep_review' => ['status' => $deepStatus, ...$deep],
    ]);
}

it('cancels only the pending or held deep reviews of older commits and completes their check as superseded', function () {
    Queue::fake([FinishFirstReviewStatusJob::class]);
    $pending = reviewsG2Review('old', 'pending');
    $held = reviewsG2Review('older', 'pending', ['held' => ['account' => 'a', 'percent' => 90, 'until' => '2027-01-01T00:00:00+00:00']]);
    $others = [reviewsG2Review('old', 'running'), reviewsG2Review('old', 'done'), reviewsG2Review('new', 'pending')];

    expect(app(StaleDeepReviews::class)->cancelOlderThan(REVIEWS_G2_PR, 'new'))->toBe(2);

    foreach ([$pending, $held] as $stale) {
        expect($stale->refresh()->deep_review)->status->toBe('cancelled')->cancelled_reason->not->toBeEmpty()->held->toBeNull();
        Queue::assertPushed(FinishFirstReviewStatusJob::class, fn (FinishFirstReviewStatusJob $job): bool => $job->prReviewId === $stale->id && $job->state === 'failed');
    }
    expect(array_map(fn (PrReview $review): string => $review->refresh()->deep_review['status'], $others))->toBe(['running', 'done', 'pending']);
    Queue::assertPushed(FinishFirstReviewStatusJob::class, 2);
    Http::assertSent(fn ($request) => $request->method() === 'PATCH' && str_ends_with($request->url(), '/repos/acme/app/check-runs/77')
        && $request['conclusion'] === 'neutral' && $request['output']['title'] === 'Superseded by a newer check');
});

it('cancels a stale deep review when a newer round is enqueued', function () {
    $stale = reviewsG2Review('old', 'pending');
    app()->instance(EnqueuePrReview::class, $enqueue = new class extends EnqueuePrReview
    {
        public function originSkipCodes(Repository $repository, array $pr): array
        {
            return [];
        }
    });

    $enqueue($this->repository, ['number' => 7, 'html_url' => REVIEWS_G2_PR, 'title' => 'Change', 'user' => ['login' => 'dev'],
        'head' => ['sha' => 'new', 'ref' => 'feature'], 'base' => ['sha' => 'base', 'ref' => 'main']], 'full');

    expect($stale->refresh()->deep_review['status'])->toBe('cancelled');
});

it('says on the first review that the cancelled deep review did not finish', function () {
    $stale = reviewsG2Review('old', 'cancelled', ['fast_github_review_id' => 7001, 'fast' => ['body' => 'First findings.']]);
    $stale->update(['repo' => 'app']);

    app()->call([new FinishFirstReviewStatusJob($stale->id, 'failed'), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/pulls/7/reviews/7001')
        && str_contains((string) $request['body'], 'did not finish') && str_ends_with((string) $request['body'], 'First findings.'));
});

it('hands what an earlier deep review proved to the next round as hints', function () {
    $older = reviewsG2Review('older', 'done');
    PrReviewCandidate::factory()->reproduced()->create(['pr_review_id' => $older->id, 'claim' => 'From an older round.']);
    $old = reviewsG2Review('old', 'done');
    PrReviewCandidate::factory()->reproduced()->create(['pr_review_id' => $old->id, 'file_path' => 'app/A.php', 'line_number' => 4, 'claim' => 'Divides by zero.']);
    PrReviewCandidate::factory()->create(['pr_review_id' => $old->id, 'outcome' => 'traced', 'claim' => 'Leaks the handle.']);
    PrReviewCandidate::factory()->create(['pr_review_id' => $old->id, 'outcome' => 'unproven', 'claim' => 'Maybe slow.']);
    PrReviewCandidate::factory()->reproduced()->create(['pr_review_id' => reviewsG2Review('new', 'done')->id, 'claim' => 'Same commit.']);

    $hints = app(StaleDeepReviews::class)->hints(REVIEWS_G2_PR, 'new');

    expect(array_column($hints, 'claim'))->toBe(['Divides by zero.', 'Leaks the handle.'])
        ->and($hints[0])->toMatchArray(['file' => 'app/A.php', 'line' => 4, 'outcome' => 'reproduced'])
        ->and(app(StaleDeepReviews::class)->hints('https://github.com/acme/app/pull/8', 'new'))->toBe([]);

    $task = YakTask::factory()->create(['mode' => TaskMode::Review]);
    $context = ['prNumber' => 7, 'prTitle' => 't', 'prBody' => 'b', 'prAuthor' => 'm', 'baseBranch' => 'main', 'headBranch' => 'f',
        'diffSummary' => '', 'reviewScope' => 'full', 'changedFiles' => ['app/A.php'], 'repoAgentInstructions' => '',
        'pathExcludes' => [], 'linearTicket' => null, 'priorFindings' => []];

    expect(YakPromptBuilder::taskPrompt($task, $context + ['deepReviewHints' => $hints]))
        ->toContain('An earlier deep review proved these')->toContain('Divides by zero.')
        ->and(YakPromptBuilder::taskPrompt($task, $context))->not->toContain('An earlier deep review proved these');
});

it('never runs a deep review that a newer round cancelled', function () {
    $review = reviewsG2Review('old', 'cancelled');
    $agent = mock(AgentRunner::class);
    $agent->shouldNotReceive('run');

    app(DeepReviewRunner::class)->run($review->task, $this->repository, $review, DeepReviewPlan::none(), 'container', [], [], $agent, 600, fn (): ?string => null, '', false);

    expect($review->refresh()->deep_review['status'])->toBe('cancelled');
});
