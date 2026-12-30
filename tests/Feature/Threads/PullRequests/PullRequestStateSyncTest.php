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
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

const PULL_REQUEST_NINE_URL = 'https://github.com/acme/api/pull/9';

beforeEach(function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    Queue::fake()->except(ProcessWebhookJob::class);

    $this->thread = Thread::factory()->create();
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme-api', 'pr_url' => PULL_REQUEST_NINE_URL, 'pr_number' => 9, 'status' => TaskStatus::Success]);
    $this->row = ThreadRepository::factory()->for($this->thread)->withPullRequest(9)->create(['repo' => 'acme-api', 'pull_request_url' => PULL_REQUEST_NINE_URL]);
});

function sendNinthPullRequestAction(string $action, bool $merged = false): void
{
    (new ChannelServiceProvider(app()))->boot();
    $payload = [
        'action' => $action,
        'pull_request' => ['html_url' => PULL_REQUEST_NINE_URL, 'number' => 9, 'merged' => $merged, 'merged_by' => $merged ? ['login' => 'Jane-C'] : null, 'merged_at' => $merged ? now()->toIso8601String() : null, 'closed_at' => now()->toIso8601String(), 'head' => ['ref' => 'yak/x', 'sha' => 'abc'], 'base' => ['ref' => 'main', 'sha' => 'def']],
        'repository' => ['full_name' => 'acme/api'],
    ];

    test()->postJson('/webhooks/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
        'X-GitHub-Event' => 'pull_request',
    ])->assertOk();
}

/** @return array{0: string, 1: string} the state on the thread page and in the environment answer */
function statesShownFor(Thread $thread): array
{
    test()->withoutVite();
    $user = User::factory()->create();
    $page = null;

    test()->actingAs($user)->get("/threads/{$thread->public_id}")->assertInertia(function (Assert $assert) use (&$page): void {
        $page = $assert->toArray()['props']['pullRequest'];
    });

    return [$page['state'], test()->actingAs($user)->getJson("/threads/{$thread->public_id}/environment")->json('pullRequest.state')];
}

/** @param array<int, array<string, mixed>|Throwable> $answers by pull request number */
function pullRequestsOnGitHubForReconcile(array $answers): void
{
    config()->set('yak.channels.github.installation_id', 1);
    test()->mock(AppService::class, function ($mock) use ($answers): void {
        $mock->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
        $mock->shouldReceive('getPullRequest')->andReturnUsing(function (int $installation, string $repository, int $number) use ($answers): array {
            $answer = $answers[$number];

            return $answer instanceof Throwable ? throw $answer : $answer;
        });
    });
}

it('shows a merged pull request as merged, with the Yak user who merged it', function () {
    $merger = User::factory()->create(['github_login' => 'jane-c']);

    sendNinthPullRequestAction('closed', merged: true);

    expect($this->row->refresh())->pull_request_state->toBe('merged')->merged_by_user_id->toBe($merger->id)
        ->and(statesShownFor($this->thread))->toBe(['merged', 'merged']);
});

it('shows a pull request closed without merging as closed, and a reopened one as open', function () {
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 9, 'pr_url' => PULL_REQUEST_NINE_URL]);

    sendNinthPullRequestAction('closed');

    expect($this->row->refresh()->pull_request_state)->toBe('closed')
        ->and(statesShownFor($this->thread))->toBe(['closed', 'closed']);

    sendNinthPullRequestAction('reopened');

    expect($this->row->refresh())->pull_request_state->toBe('open')->pull_request_closed_at->toBeNull()
        ->and($this->task->refresh()->prState())->toBe('open')
        ->and($review->refresh()->pr_closed_at)->toBeNull()
        ->and(statesShownFor($this->thread))->toBe(['open', 'open']);
});

it('reconciles an open row of a thread that already closed, and reviewed pull requests of people', function () {
    $this->task->forceFill(['pr_merged_at' => now()->subDay()])->save();
    $this->thread->forceFill(['status' => 'closed', 'closed_at' => now()->subDay(), 'close_reason' => 'pr_merged'])->save();
    $merged = PrReview::factory()->create(['repo' => 'acme/web', 'pr_number' => 41, 'pr_url' => 'https://github.com/acme/web/pull/41']);
    $stillOpen = PrReview::factory()->create(['repo' => 'acme/web', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/web/pull/42']);
    $ended = ['state' => 'closed', 'merged' => true, 'merged_at' => now()->subDay()->toIso8601String(), 'closed_at' => now()->subDay()->toIso8601String()];
    pullRequestsOnGitHubForReconcile([9 => $ended, 41 => $ended, 42 => ['state' => 'open', 'merged' => false, 'merged_at' => null, 'closed_at' => null]]);

    $this->artisan('yak:reconcile-pr-state')->assertSuccessful();

    expect($this->row->refresh()->pull_request_state)->toBe('merged')
        ->and($merged->refresh()->pr_merged_at)->not->toBeNull()
        ->and($merged->pr_closed_at)->not->toBeNull()
        ->and($stillOpen->refresh()->pr_closed_at)->toBeNull();
});

it('marks a pull request that GitHub does not answer for as checked, so it does not hold a place in every batch', function () {
    Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api']);
    pullRequestsOnGitHubForReconcile([9 => new RuntimeException('Not Found')]);

    $this->artisan('yak:reconcile-pr-state')->assertSuccessful();

    expect($this->task->refresh()->pr_state_checked_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});
