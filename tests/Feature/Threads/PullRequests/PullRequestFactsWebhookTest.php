<?php

use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Threads\PullRequests\PullRequestFacts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    config()->set('yak.followup.github_review_triage_enabled', true);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);

    Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app', 'ci_system' => 'github_actions']);
    $this->row = ThreadRepository::factory()->for(Thread::factory()->create())->withPullRequest(42)->create(['repo' => 'acme-app']);
});

function postFactsEvent(string $event, array $payload): TestResponse
{
    $payload += ['repository' => ['full_name' => 'acme/app']];

    return test()->postJson('/webhooks/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
        'X-GitHub-Event' => $event,
    ])->assertOk();
}

function postFactsAction(string $action, array $overrides = []): void
{
    postFactsEvent('pull_request', ['action' => $action, 'pull_request' => $overrides + ['number' => 42, 'draft' => false, 'head' => ['sha' => 'abc'], 'created_at' => '2026-11-24T10:00:00Z']]);
}

function postFactsReview(string $state, string $action = 'submitted', string $login = 'Alex', string $commit = 'abc'): TestResponse
{
    return postFactsEvent('pull_request_review', [
        'action' => $action,
        'review' => ['id' => 9, 'state' => $state, 'body' => '', 'commit_id' => $commit, 'user' => ['login' => $login, 'type' => 'User']],
        'pull_request' => ['number' => 42],
    ]);
}

it('records draft, head commit and opening time from pull request events', function () {
    postFactsAction('opened', ['draft' => true]);

    expect($this->row->refresh())->pull_request_is_draft->toBeTrue()->pull_request_head_sha->toBe('abc')
        ->and($this->row->pull_request_opened_at->toIso8601String())->toBe('2026-11-24T10:00:00+00:00');

    postFactsAction('ready_for_review');
    expect($this->row->refresh()->pull_request_is_draft)->toBeFalse();

    postFactsAction('converted_to_draft', ['draft' => true]);
    expect($this->row->refresh()->pull_request_is_draft)->toBeTrue();

    postFactsAction('synchronize', ['head' => ['sha' => 'def']]);
    expect($this->row->refresh()->pull_request_head_sha)->toBe('def');
});

it('keeps the latest verdict of each person, which a comment does not replace', function () {
    $reviews = fn (): ?array => $this->row->refresh()->pull_request_reviews;

    postFactsReview('APPROVED', login: 'yak-bot[bot]');
    expect($reviews())->toBeNull();

    postFactsReview('APPROVED');
    postFactsReview('COMMENTED', commit: 'def');
    expect($reviews())->toBe(['alex' => ['state' => 'approved', 'commitSha' => 'abc']]);

    postFactsReview('CHANGES_REQUESTED');
    expect($reviews()['alex']['state'])->toBe('changes_requested');

    postFactsReview('DISMISSED', 'dismissed');
    expect($reviews()['alex']['state'])->toBe('dismissed');
});

it('lists a thread under approved after the viewer approves the head commit, also with review triage off', function () {
    config()->set('yak.followup.github_review_triage_enabled', false);
    $viewer = User::factory()->create(['github_login' => 'Alex']);
    $this->row->thread->forceFill(['created_by_user_id' => $viewer->id])->save();
    $this->row->forceFill(['pull_request_head_sha' => 'abc'])->save();

    postFactsReview('approved');

    $this->actingAs($viewer)->getJson(route('threads.list', ['filter' => 'review']))
        ->assertOk()
        ->assertJsonPath('review.approved.0.id', $this->row->thread->public_id)
        ->assertJsonCount(0, 'review.notReviewed');
});

it('keeps the review handler running when recording the facts throws', function () {
    $facts = Mockery::mock(PullRequestFacts::class);
    $facts->shouldReceive('recordReview')->andThrow(new RuntimeException('storage down'));
    $facts->shouldReceive('rowsForEvent')->andReturn(new Collection);
    $facts->shouldReceive('touchThreads');
    app()->instance(PullRequestFacts::class, $facts);
    Log::spy();

    postFactsReview('approved')->assertJsonMissingPath('error');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Recording pull request facts failed'
        && $context['repository'] === 'acme/app' && $context['pullRequestNumber'] === 42)->once();
});
