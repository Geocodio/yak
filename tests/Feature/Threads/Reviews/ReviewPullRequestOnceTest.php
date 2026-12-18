<?php

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\ReviewSkipCode;
use App\Enums\TaskMode;
use App\Jobs\Threads\ReviewPullRequestOnceJob;
use App\Models\ActionRun;
use App\Models\PrReviewSkip;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane] = addressScenario(['pr_review_enabled' => false]);
    $this->jane->update(['github_id' => 501]);
    $this->repository = Repository::query()->where('slug', 'acme/app')->firstOrFail();
    YakTask::query()->where('mode', TaskMode::Review)->delete();
});

/** @param array<string, mixed> $overrides */
function onceGitHubPullRequest(array $overrides = []): void
{
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(array_replace_recursive([
        'number' => 214, 'html_url' => 'https://github.com/acme/app/pull/214', 'title' => 'Export usage as CSV', 'body' => '', 'draft' => false,
        'user' => ['login' => 'jane', 'id' => 501, 'type' => 'User'],
        'head' => ['ref' => 'export', 'sha' => 'a41c9e2', 'repo' => ['full_name' => 'acme/app']], 'base' => ['ref' => 'main', 'sha' => 'b'],
    ], $overrides));
    app()->instance(GitHubAppService::class, $github);
}

it('queues the review on the request and calls nobody', function (): void {
    Queue::fake();
    Http::preventStrayRequests();

    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app'])->assertRedirect();
    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);

    Queue::assertPushed(ReviewPullRequestOnceJob::class, 1);
    expect(ActionRun::query()->where('kind', 'review-once:acme/app#214')->value('status'))->toBe('pending');
    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 999]), ['repo' => 'acme/app'])->assertNotFound();
});

it('reviews once while reviews are off for the repository, ignoring only that reason', function (): void {
    Bus::fake()->except(ReviewPullRequestOnceJob::class);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->jane), 'write');
    onceGitHubPullRequest();

    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);

    $task = YakTask::query()->where('mode', TaskMode::Review)->sole();
    expect(json_decode((string) $task->context, true)['skip_bypass'])->toBe('review_disabled')
        ->and(ActionRun::query()->where('kind', 'review-once:acme/app#214')->value('status'))->toBe('done')
        ->and($this->repository->refresh()->pr_review_enabled)->toBeFalse();
});

it('reviews a pull request from a fork once, and still refuses a second reason or a person without write access', function (): void {
    Bus::fake()->except(ReviewPullRequestOnceJob::class);
    $this->repository->update(['pr_review_enabled' => true]);
    PrReviewSkip::factory()->create(['pr_url' => 'https://github.com/acme/app/pull/214', 'repo' => 'acme/app', 'pr_number' => 214, 'code' => 'fork', 'reason' => 'From a fork']);
    onceGitHubPullRequest(['head' => ['repo' => ['full_name' => 'outsider/app']]]);

    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->jane), 'read');
    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);
    expect(ActionRun::query()->latest('id')->first())->status->toBe('failed')->message->toBe('Only people with write access to the repository can start this review.')
        ->and(YakTask::query()->where('mode', TaskMode::Review)->count())->toBe(0);

    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->jane), 'write');
    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);
    expect(json_decode((string) YakTask::query()->where('mode', TaskMode::Review)->sole()->context, true)['skip_bypass'])->toBe('fork')
        ->and(PrReviewSkip::query()->count())->toBe(0);

    YakTask::query()->where('mode', TaskMode::Review)->delete();
    $this->repository->update(['pr_review_enabled' => false]);
    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);
    expect(ActionRun::query()->latest('id')->first()->message)->toBe('Yak will not review this pull request: pull requests from forks are not reviewed.')
        ->and(YakTask::query()->where('mode', TaskMode::Review)->count())->toBe(0);
});

it('refuses a draft', function (): void {
    Bus::fake()->except(ReviewPullRequestOnceJob::class);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->jane), 'write');
    onceGitHubPullRequest(['draft' => true]);

    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);

    expect(ActionRun::query()->latest('id')->first()->message)->toBe('Yak will not review this pull request: draft PR.');
});

it('refuses a pull request that is skipped for two reasons, and the enqueue never lets one bypassed reason hide another', function (): void {
    Bus::fake()->except(ReviewPullRequestOnceJob::class);
    $this->repository->update(['pr_review_enabled' => true]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->jane), 'write');
    $twoReasons = ['user' => ['login' => 'outsider', 'id' => 9], 'head' => ['repo' => ['full_name' => 'outsider/app']]];
    onceGitHubPullRequest($twoReasons);

    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);

    expect(ActionRun::query()->latest('id')->first()->message)->toBe('Yak will not review this pull request: the author is not a linked Yak user and has no write access.')
        ->and(YakTask::query()->where('mode', TaskMode::Review)->count())->toBe(0);

    $pullRequest = app(GitHubAppService::class)->getPullRequest(42, 'acme/app', 214);
    expect(app(EnqueuePrReview::class)->skipCodes($this->repository, $pullRequest))->toBe([ReviewSkipCode::Fork, ReviewSkipCode::AuthorNotAllowed])
        ->and(app(EnqueuePrReview::class)->dispatch($this->repository, $pullRequest, 'full', null, ReviewSkipCode::Fork))->toBeNull()
        ->and(YakTask::query()->where('mode', TaskMode::Review)->count())->toBe(0);
});

it('loads the pull request by the repository GitHub name, not its slug', function (): void {
    Bus::fake()->except(ReviewPullRequestOnceJob::class);
    $this->repository->update(['github_full_name' => 'acme-org/app']);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->jane), 'write');
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->withArgs(fn ($installation, string $repo, int $number): bool => $repo === 'acme-org/app')->once()->andReturn([]);
    app()->instance(GitHubAppService::class, $github);

    $this->actingAs($this->jane)->post(route('threads.reviews.once', [$this->thread, 214]), ['repo' => 'acme/app']);
});
