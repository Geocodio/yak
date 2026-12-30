<?php

use App\Channels\GitHub\AppService;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Providers\ChannelServiceProvider;
use App\Services\Threads\PullRequests\PullRequestFacts;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app', 'default_branch' => 'main', 'ci_system' => 'github_actions']);
    $this->row = ThreadRepository::factory()->for(Thread::factory()->create())->withPullRequest(42)->create(['repo' => 'acme-app']);
});

function refreshPullRequest42(array $pullRequest, bool|Throwable $hasRequiredChecks = false): RefreshPullRequestMergeabilityJob
{
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getPullRequest')->with(0, 'acme/app', 42)->andReturn($pullRequest);
    $required = $github->shouldReceive('hasRequiredStatusChecks')->with(0, 'acme/app', 'main');
    $hasRequiredChecks instanceof Throwable ? $required->andThrow($hasRequiredChecks) : $required->andReturn($hasRequiredChecks);
    app()->instance(AppService::class, $github);
    $facts = Mockery::mock(PullRequestFacts::class, [$github])->makePartial();
    $facts->shouldReceive('refreshReviewDecision');

    $job = (new RefreshPullRequestMergeabilityJob('acme/app', 42))->withFakeQueueInteractions();
    $job->handle($github, $facts);

    return $job;
}

function postRefreshWebhook(string $event, array $payload): void
{
    test()->postJson('/webhooks/github', $payload + ['repository' => ['full_name' => 'acme/app']], [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload + ['repository' => ['full_name' => 'acme/app']]), 'secret'),
        'X-GitHub-Event' => $event,
    ])->assertOk();
}

it('stores the mergeable state and whether the base requires checks, and waits while GitHub computes', function () {
    $dirty = ['mergeable' => false, 'mergeable_state' => 'dirty', 'base' => ['ref' => 'main']];

    refreshPullRequest42(['mergeable' => true, 'mergeable_state' => 'clean', 'base' => ['ref' => 'main']], true)->assertNotReleased();

    expect($this->row->refresh())->pull_request_mergeable_state->toBe('clean')->base_has_required_checks->toBeTrue();

    refreshPullRequest42(['mergeable' => null, 'mergeable_state' => 'unknown', 'base' => ['ref' => 'main']], new RuntimeException('GitHub is down'))->assertReleased(15);

    expect($this->row->refresh())->pull_request_mergeable_state->toBe('clean')->base_has_required_checks->toBeTrue();
});

it('stores whether GitHub wants an approval, and keeps it when GitHub does not answer', function () {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake());
    Http::fakeSequence('api.github.com/graphql')
        ->push(['data' => ['repository' => ['pullRequest' => ['reviewDecision' => 'REVIEW_REQUIRED', 'baseRef' => ['branchProtectionRule' => ['requiredApprovingReviewCount' => 1]]]]]])
        ->push(['message' => 'Server Error'], 500)
        ->push(['data' => ['repository' => ['pullRequest' => ['reviewDecision' => null, 'baseRef' => ['branchProtectionRule' => null]]]]]);
    $stored = function (): array {
        app(PullRequestFacts::class)->refreshReviewDecision('acme/app', 42);

        return array_values($this->row->fresh()->only(['pull_request_review_decision', 'pull_request_required_approvals']));
    };

    expect($stored())->toBe(['review_required', 1])
        ->and($stored())->toBe(['review_required', 1])
        ->and($stored())->toBe(['none', null]);
});

it('queues a refresh for a new commit and a new base, not for a new title', function () {
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);
    $send = function (string $action, array $extra = []): void {
        postRefreshWebhook('pull_request', ['action' => $action, 'pull_request' => ['number' => 42, 'draft' => false, 'head' => ['sha' => 'abc']], ...$extra]);
        Cache::lock(UniqueLock::getKey(new RefreshPullRequestMergeabilityJob('acme/app', 42)))->forceRelease();
    };

    $send('synchronize');
    $send('edited', ['changes' => ['base' => ['ref' => ['from' => 'dev']]]]);
    $send('edited', ['changes' => ['title' => ['from' => 'x']]]);

    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, 2);
    Queue::assertPushed(fn (RefreshPullRequestMergeabilityJob $job) => $job->repoFullName === 'acme/app' && $job->prNumber === 42);
});

it('queues the open pull requests that a pushed branch is the base of', function (string $branch, array $numbers) {
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);
    $row = fn () => ThreadRepository::factory()->for(Thread::factory());
    $row()->withPullRequest(43)->create(['repo' => 'acme-app', 'pull_request_base_branch' => 'release/2']);
    $row()->withPullRequest(44, 'merged')->create(['repo' => 'acme-app']);
    $row()->create(['repo' => 'acme-app', 'pull_request_state' => 'open', 'pull_request_number' => null]);

    postRefreshWebhook('push', ['ref' => "refs/heads/{$branch}", 'after' => 'def']);

    expect(Queue::pushed(RefreshPullRequestMergeabilityJob::class)->pluck('prNumber')->sort()->values()->all())->toBe($numbers);
})->with([
    'default branch' => ['main', [42, 43]],
    'another base branch' => ['release/2', [43]],
    'a branch nobody is based on' => ['feature', []],
]);
