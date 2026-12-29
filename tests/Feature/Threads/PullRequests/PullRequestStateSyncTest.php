<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

const SYNC_PR_URL = 'https://github.com/acme/api/pull/9';

beforeEach(function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();
    $this->withoutVite();

    $this->thread = Thread::factory()->create();
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme-api', 'pr_url' => SYNC_PR_URL, 'pr_number' => 9, 'status' => TaskStatus::Success]);
    $this->row = ThreadRepository::factory()->for($this->thread)->withPullRequest(9)->create(['repo' => 'acme-api', 'pull_request_url' => SYNC_PR_URL]);
});

function sendPullRequestAction(string $action, bool $merged = false): void
{
    $payload = [
        'action' => $action,
        'pull_request' => ['html_url' => SYNC_PR_URL, 'number' => 9, 'merged' => $merged, 'merged_by' => $merged ? ['login' => 'Jane-C'] : null, 'merged_at' => $merged ? now()->toIso8601String() : null, 'closed_at' => now()->toIso8601String(), 'head' => ['ref' => 'yak/x', 'sha' => 'abc'], 'base' => ['ref' => 'main', 'sha' => 'def']],
        'repository' => ['full_name' => 'acme/api'],
    ];

    test()->postJson('/webhooks/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
        'X-GitHub-Event' => 'pull_request',
    ])->assertOk();
}

function shownPullRequestStates(Thread $thread): array
{
    $user = User::factory()->create();
    $page = null;

    test()->actingAs($user)->get("/threads/{$thread->public_id}")->assertInertia(function (Assert $assert) use (&$page): void {
        $page = $assert->toArray()['props']['pullRequest'];
    });

    $environment = test()->actingAs($user)->getJson("/threads/{$thread->public_id}/environment")->json('pullRequest.state');

    return [$page['state'], $environment];
}

it('shows a merged pull request as Merged in the header and the sidebar, and records the Yak user who merged it', function () {
    $merger = User::factory()->create(['github_login' => 'jane-c']);
    sendPullRequestAction('closed', merged: true);

    expect($this->row->refresh()->pull_request_state)->toBe('merged')
        ->and($this->row->merged_by_user_id)->toBe($merger->id)
        ->and(shownPullRequestStates($this->thread))->toBe(['merged', 'merged']);
});

it('shows a pull request closed without merging as Closed in the header and the sidebar', function () {
    sendPullRequestAction('closed');

    expect($this->row->refresh()->pull_request_state)->toBe('closed')
        ->and(shownPullRequestStates($this->thread))->toBe(['closed', 'closed']);
});

it('puts a reopened pull request back to Open everywhere', function () {
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 9, 'pr_url' => SYNC_PR_URL]);
    sendPullRequestAction('closed');
    sendPullRequestAction('reopened');

    expect($this->row->refresh()->pull_request_state)->toBe('open')
        ->and($this->row->pull_request_closed_at)->toBeNull()
        ->and($this->task->refresh()->prState())->toBe('open')
        ->and($review->refresh()->pr_closed_at)->toBeNull()
        ->and(shownPullRequestStates($this->thread))->toBe(['open', 'open']);
});

it('reconciles an open row of a primary repository whose thread already closed', function () {
    $this->task->forceFill(['pr_merged_at' => now()->subDay()])->save();
    $this->thread->forceFill(['status' => 'closed', 'closed_at' => now()->subDay(), 'close_reason' => 'pr_merged'])->save();
    expect($this->row->refresh()->pull_request_state)->toBe('open');

    $this->mock(AppService::class, function ($mock): void {
        $mock->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
        $mock->shouldReceive('getPullRequest')->andReturn(['state' => 'closed', 'merged' => true, 'merged_at' => now()->subDay()->toIso8601String(), 'closed_at' => now()->subDay()->toIso8601String()]);
    });
    config()->set('yak.channels.github.installation_id', 1);

    $this->artisan('yak:reconcile-pr-state')->assertSuccessful();

    expect($this->row->refresh()->pull_request_state)->toBe('merged')
        ->and(shownPullRequestStates($this->thread))->toBe(['merged', 'merged']);
});

it('records a closed pull request of a person that Yak reviewed when the webhook was missed', function () {
    $reviewedUrl = 'https://github.com/acme/web/pull/41';
    $review = PrReview::factory()->create(['repo' => 'acme/web', 'pr_number' => 41, 'pr_url' => $reviewedUrl]);
    $stillOpen = PrReview::factory()->create(['repo' => 'acme/web', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/web/pull/42']);
    $this->task->forceFill(['pr_merged_at' => now()->subDay()])->save();
    $this->row->forceFill(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subDay()])->save();

    $this->mock(AppService::class, function ($mock): void {
        $mock->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
        $mock->shouldReceive('getPullRequest')->with(1, 'acme/web', 41)->andReturn(['state' => 'closed', 'merged' => true, 'merged_at' => now()->subDay()->toIso8601String(), 'closed_at' => now()->subDay()->toIso8601String()]);
        $mock->shouldReceive('getPullRequest')->with(1, 'acme/web', 42)->andReturn(['state' => 'open', 'merged' => false, 'merged_at' => null, 'closed_at' => null]);
    });
    config()->set('yak.channels.github.installation_id', 1);

    $this->artisan('yak:reconcile-pr-state')->assertSuccessful();

    expect($review->refresh()->pr_merged_at)->not->toBeNull()
        ->and($review->pr_closed_at)->not->toBeNull()
        ->and($stillOpen->refresh()->pr_closed_at)->toBeNull();
});

it('marks a pull request GitHub does not answer for as checked, so it does not hold a place in every batch', function () {
    Repository::query()->firstOrCreate(['slug' => 'acme-api'], Repository::factory()->make(['slug' => 'acme-api', 'github_full_name' => 'acme/api'])->getAttributes());

    $this->mock(AppService::class, function ($mock): void {
        $mock->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
        $mock->shouldReceive('getPullRequest')->andThrow(new RuntimeException('Not Found'));
    });
    config()->set('yak.channels.github.installation_id', 1);

    $this->artisan('yak:reconcile-pr-state')->assertSuccessful();

    expect($this->task->refresh()->pr_state_checked_at)->not->toBeNull();
});
