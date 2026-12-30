<?php

use App\Channels\GitHub\AppService;
use App\Jobs\RecordThreadStatesJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Threads\PullRequests\PullRequestFacts;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

function listsDeliverGitHub(string $event, array $payload): TestResponse
{
    return test()->postJson('/webhooks/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
        'X-GitHub-Event' => $event,
    ]);
}

describe('GitHub facts for the thread state', function () {
    beforeEach(function () {
        config()->set('yak.channels.github', [
            'app_id' => '123',
            'private_key' => 'key',
            'webhook_secret' => 'secret',
            'app_bot_login' => 'yak-bot[bot]',
            'installation_id' => 0,
        ]);
        (new ChannelServiceProvider(app()))->boot();
        Queue::fake()->except(ProcessWebhookJob::class);
        Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api']);
        $this->thread = Thread::factory()->create(['last_pull_request_event_at' => null]);
        $this->row = ThreadRepository::factory()->for($this->thread)->withPullRequest(7)->create(['repo' => 'acme-api', 'pull_request_head_sha' => 'abc']);
    });

    it('keeps the requested reviewers, without Yak and bots, until they review', function () {
        $payload = fn (string $action) => [
            'action' => $action,
            'pull_request' => ['number' => 7, 'requested_reviewers' => []],
            'requested_reviewer' => ['login' => 'Sam'],
            'repository' => ['full_name' => 'acme/api'],
        ];

        listsDeliverGitHub('pull_request', $payload('review_requested'));
        expect($this->row->refresh()->pull_request_requested_reviewers)->toBe(['sam']);

        listsDeliverGitHub('pull_request', $payload('review_request_removed'));
        expect($this->row->refresh()->pull_request_requested_reviewers)->toBe([]);

        listsDeliverGitHub('pull_request', [
            'action' => 'opened',
            'pull_request' => ['number' => 7, 'head' => ['sha' => 'abc'], 'requested_reviewers' => [['login' => 'Sam'], ['login' => 'yak-bot[bot]']]],
            'repository' => ['full_name' => 'acme/api'],
        ]);

        expect($this->row->refresh()->pull_request_requested_reviewers)->toBe(['sam']);

        $copilot = ['login' => 'Copilot', 'type' => 'Bot'];
        $copilotPayload = fn (string $action, array $pullRequest = []) => [
            'action' => $action,
            'pull_request' => ['number' => 7, 'head' => ['sha' => 'abc'], ...$pullRequest],
            'requested_reviewer' => $copilot,
            'repository' => ['full_name' => 'acme/api'],
        ];

        $this->row->update(['pull_request_requested_reviewers' => []]);
        listsDeliverGitHub('pull_request', $copilotPayload('review_requested'));
        expect($this->row->refresh()->pull_request_requested_reviewers)->toBe([]);

        listsDeliverGitHub('pull_request', $copilotPayload('opened', ['requested_reviewers' => [['login' => 'Sam', 'type' => 'User'], $copilot]]));
        expect($this->row->refresh()->pull_request_requested_reviewers)->toBe(['sam']);

        $this->row->update(['pull_request_requested_reviewers' => ['sam', 'kim']]);
        $this->mock(AppService::class)->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');

        listsDeliverGitHub('pull_request_review', [
            'action' => 'submitted',
            'review' => ['state' => 'approved', 'commit_id' => 'abc', 'user' => ['login' => 'Sam']],
            'pull_request' => ['number' => 7],
            'repository' => ['full_name' => 'acme/api'],
        ]);

        expect($this->row->refresh()->pull_request_requested_reviewers)->toBe(['kim']);
    });

    it('stamps the thread and queues a mergeability refresh for a check suite, a check run and a status', function () {
        listsDeliverGitHub('check_suite', [
            'action' => 'completed',
            'check_suite' => ['head_branch' => 'main', 'conclusion' => 'success', 'head_sha' => 'abc', 'pull_requests' => [['number' => 7]]],
            'repository' => ['full_name' => 'acme/api'],
        ]);

        expect($this->thread->refresh()->last_pull_request_event_at)->not->toBeNull();
        Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, fn ($job) => $job->prNumber === 7);

        Queue::fake()->except(ProcessWebhookJob::class);
        $this->thread->update(['last_pull_request_event_at' => null]);
        listsDeliverGitHub('check_run', [
            'action' => 'completed',
            'check_run' => ['name' => 'tests', 'head_sha' => 'abc', 'pull_requests' => [['number' => 7]]],
            'repository' => ['full_name' => 'acme/api'],
        ])->assertOk();

        Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, fn ($job) => $job->prNumber === 7);

        Queue::fake()->except(ProcessWebhookJob::class);
        $this->thread->update(['last_pull_request_event_at' => null]);
        listsDeliverGitHub('status', ['sha' => 'abc', 'state' => 'success', 'repository' => ['full_name' => 'acme/api']])->assertOk();

        Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, fn ($job) => $job->prNumber === 7);
        expect($this->thread->refresh()->last_pull_request_event_at)->not->toBeNull();

        expect((new RefreshPullRequestMergeabilityJob('acme/api', 7))->uniqueId())->toBe('acme/api#7')
            ->and((new RefreshPullRequestMergeabilityJob('acme/api', 7))->uniqueFor)->toBe(10);
    });

    it('records whether the base requires checks when the mergeability job runs', function () {
        $github = $this->mock(AppService::class);
        $github->shouldReceive('getPullRequest')->andReturn(['mergeable' => true, 'mergeable_state' => 'clean', 'base' => ['ref' => 'main'], 'head' => ['sha' => 'abc']]);
        $github->shouldReceive('hasRequiredStatusChecks')->with(0, 'acme/api', 'main')->andReturn(true);

        app()->call([new RefreshPullRequestMergeabilityJob('acme/api', 7), 'handle']);

        expect($this->row->refresh()->base_has_required_checks)->toBeTrue();
    });
});

describe('mark reviewed', function () {
    it('records the head commit as reviewed, only for a linked login that can see the thread', function () {
        $user = User::factory()->withGitHub(1, 'AMorgan')->create();
        $thread = Thread::factory()->create(['owner_user_id' => $user->id]);
        $row = ThreadRepository::factory()->for($thread)->withPullRequest(9)->create(['pull_request_head_sha' => 'sha1']);

        $this->actingAs($user)->post(route('threads.pull-requests.mark-reviewed', [$thread, 9]))->assertRedirect();

        expect($row->refresh()->pull_request_reviewed_marks)->toBe(['amorgan' => 'sha1']);

        $unlinked = User::factory()->create(['github_login' => null]);
        $unlinkedThread = Thread::factory()->create(['owner_user_id' => $unlinked->id]);
        ThreadRepository::factory()->for($unlinkedThread)->withPullRequest(9)->create(['pull_request_head_sha' => 'sha1']);

        $this->actingAs($unlinked)->post(route('threads.pull-requests.mark-reviewed', [$unlinkedThread, 9]))->assertStatus(422);

        $hidden = Thread::factory()->private(User::factory()->create())->create();
        ThreadRepository::factory()->for($hidden)->withPullRequest(9)->create(['pull_request_head_sha' => 'sha1']);

        $this->actingAs(User::factory()->withGitHub()->create())
            ->post(route('threads.pull-requests.mark-reviewed', [$hidden, 9]))
            ->assertNotFound();
    });
});

describe('thread list preferences', function () {
    it('saves the grouping, folded groups, level, order, row details and dust setting, and rejects unknown values', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->patchJson(route('settings.thread-list.update'), ['grouping' => 'date', 'collapsed' => ['state:merged']])->assertNoContent();

        expect($user->refresh()->thread_list_grouping)->toBe('date')
            ->and($user->thread_list_collapsed)->toBe(['state:merged']);

        $other = User::factory()->create();
        $this->actingAs($other);

        $this->patchJson(route('settings.thread-list.update'), ['grouping' => 'repo', 'subgroup' => 'state'])->assertNoContent();
        $this->patchJson(route('settings.thread-list.update'), ['order' => 'title', 'details' => ['time']])->assertNoContent();

        $this->getJson(route('threads.list'))
            ->assertJsonPath('grouping', 'repo')
            ->assertJsonPath('arrangement', ['subgroup' => 'state', 'order' => 'title', 'details' => ['time']]);

        $this->actingAs(User::factory()->create())
            ->patchJson(route('settings.thread-list.update'), ['grouping' => 'size', 'collapsed' => array_fill(0, 201, 'x')])
            ->assertJsonValidationErrors(['grouping', 'collapsed']);

        $third = User::factory()->create();
        $payload = fn (int $days) => ['dust_after_days' => $days];

        $this->actingAs($third)->put(route('settings.notifications.preferences'), $payload(14))->assertRedirect();
        expect($third->refresh()->dust_after_days)->toBe(14);

        $this->actingAs($third)->putJson(route('settings.notifications.preferences'), $payload(5))->assertJsonValidationErrors('dust_after_days');
    });

    it('leaves out merged threads that the picked filters do not match', function () {
        $user = User::factory()->create();
        Thread::factory()->closed()->create(['title' => 'Merged app', 'repo' => 'acme/app', 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'close_reason' => 'pr_merged', 'closed_at' => now()]);
        $this->actingAs($user);

        $this->getJson(route('threads.list', ['repos' => ['acme/app']]))->assertJsonPath('merged.0.title', 'Merged app');
        $this->getJson(route('threads.list', ['repos' => ['acme/docs']]))->assertJsonPath('merged', []);
    });
});

it('records the thread states after stamping a pull request event, as a bulk update fires no model event', function () {
    $row = ThreadRepository::factory()->create(['pull_request_number' => 9]);

    app(PullRequestFacts::class)->touchThreads(collect([$row]));

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job) => $job->rootThreadId === $row->thread_id);
});
