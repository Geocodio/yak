<?php

use App\Channels\GitHub\AppService;
use App\Jobs\DismissYakApprovalJob;
use App\Models\PrReview;
use App\Models\Repository;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    configureFakeGitHubApp();
    Repository::factory()->create(['slug' => 'app', 'github_full_name' => 'acme/app']);
    $this->review = PrReview::factory()->create(['repo' => 'app', 'pr_number' => 7, 'github_review_id' => 4242]);
    $this->dismiss = fn () => (new DismissYakApprovalJob($this->review->id))->handle(app(AppService::class));
});

const DISMISSAL_URL = 'api.github.com/repos/acme/app/pulls/7/reviews/4242/dismissals';

it('stamps the approval only once GitHub confirmed the dismissal, on a retry too', function () {
    Http::fake(gitHubTokenFake() + [DISMISSAL_URL => Http::sequence()->push([], 500)->push([], 200)]);

    expect($this->dismiss)->toThrow(RequestException::class)
        ->and($this->review->fresh()->dismissed_at)->toBeNull();

    ($this->dismiss)();

    expect($this->review->fresh()->dismissed_at?->toIso8601String())->toBe(now()->toIso8601String());
});

it('sends nothing for a review that is already dismissed', function () {
    $this->review->update(['dismissed_at' => now()]);

    ($this->dismiss)();

    Http::assertNothingSent();
});

it('stamps a refused dismissal only when the review no longer approves', function (int $status, array $current, bool $isStamped) {
    Http::fake(gitHubTokenFake() + [
        DISMISSAL_URL => Http::response([], 422),
        'api.github.com/repos/acme/app/pulls/7/reviews/4242' => Http::response($current, $status),
    ]);

    $thrown = rescue($this->dismiss, fn (Throwable $e): Throwable => $e, false);

    expect($thrown instanceof RequestException)->toBe(! $isStamped)
        ->and($this->review->fresh()->dismissed_at !== null)->toBe($isStamped);
})->with([
    'dismissed' => [200, ['state' => 'DISMISSED'], true],
    'still approved' => [200, ['state' => 'APPROVED'], false],
    'deleted' => [404, [], true],
]);

it('retries five times with a growing pause and logs an error when the last one fails', function () {
    Log::spy();
    $job = new DismissYakApprovalJob($this->review->id);

    $job->failed(new RuntimeException('422'));

    expect($job->tries)->toBe(5)->and($job->backoff())->toBe([30, 120, 600, 1800]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => ($context['pr_review_id'] ?? null) === $this->review->id);
});
