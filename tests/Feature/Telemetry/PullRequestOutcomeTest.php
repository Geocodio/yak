<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\ChannelRegistry;
use App\Channels\GitHub\AppService;
use App\Enums\DeploymentStatus;
use App\Enums\NotificationType;
use App\Enums\ThreadStatus;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\BranchDeployment;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\TelemetryEvent;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\FollowUpTaskFactory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function outcomeEvent(string $name): TelemetryEvent
{
    return TelemetryEvent::where('name', $name)->sole();
}

function connectGitHubForOutcomes(): void
{
    config(['yak.channels.github.installation_id' => 99, 'yak.git_user_email' => 'yak@noreply.github.com']);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'ghs', 'expires_at' => now()->addHour()]);
}

/** @return array<string, mixed> */
function closedPullRequest(bool $merged): array
{
    $endedAt = now()->toIso8601ZuluString();

    return ['state' => 'closed', 'merged' => $merged, 'merged_at' => $merged ? $endedAt : null, 'closed_at' => $endedAt];
}

it('records how long a notification and a deployment state took', function () {
    config(['yak.channels.slack' => ['driver' => 'slack', 'bot_token' => 'xoxb', 'signing_secret' => 's']]);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    (new ChannelServiceProvider(app()))->boot();
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);
    $deployment = BranchDeployment::factory()->starting()->create(['updated_at' => now()->subSeconds(45)]);
    Queue::fake();

    (new SendNotificationJob($task, NotificationType::Progress, 'Working on it'))->handle(app(ChannelRegistry::class));
    $deployment->update(['status' => DeploymentStatus::Running]);

    $sent = outcomeEvent('notification.sent');
    expect($sent->yak_task_id)->toBe($task->id)
        ->and($sent->properties)->toMatchArray(['type' => 'progress', 'channel' => 'slack'])
        ->and($sent->properties['length'])->toBeGreaterThan(0)
        ->and($sent->duration_ms)->toBeInt();

    $changed = outcomeEvent('deployment.status_changed');
    expect([$changed->subject_type, $changed->subject_id, $changed->repo, $changed->duration_ms])->toBe(['BranchDeployment', $deployment->id, $deployment->repository->slug, 45_000])
        ->and($changed->properties)->toMatchArray(['from' => 'starting', 'to' => 'running', 'failure_reason' => null]);
});

it('stamps a pull request when it opens and records the time from the request', function () {
    connectGitHubForOutcomes();
    Http::fake([
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/acme/widgets/pull/7']),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'acme/widgets', 'created_at' => now()->subMinutes(12), 'attempts' => 1]);
    Queue::fake();

    (new CreatePullRequestJob($task, isLargeChange: true))->handle(app(AppService::class));

    $event = outcomeEvent('pr.opened');
    expect($task->refresh()->pr_opened_at)->not->toBeNull()
        ->and($event->properties)->toMatchArray(['pr_number' => 7, 'large_change' => true, 'attempts' => 1])
        ->and($event->duration_ms)->toBe(12 * 60_000);
});

it('stamps every task and review of a merged pull request once, with the time it was open', function () {
    Queue::fake();
    $root = YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/widgets/pull/9', 'pr_number' => 9, 'created_at' => now()->subDays(3), 'pr_opened_at' => now()->subDays(2)]);
    $child = YakTask::factory()->awaitingCi()->create(['parent_task_id' => $root->id, 'pr_url' => $root->pr_url, 'pr_number' => 9]);
    $review = PrReview::factory()->create(['pr_url' => $root->pr_url]);

    $recorded = app(RecordPullRequestOutcome::class)->record($root->pr_url, merged: true, mergedAt: now(), via: 'reconcile', humanCommits: 2);
    app(RecordPullRequestOutcome::class)->record($root->pr_url, merged: true);

    expect($recorded)->toBeTrue()
        ->and($root->refresh()->pr_merged_at)->not->toBeNull()
        ->and($root->pr_closed_at)->toBeNull()
        ->and($root->human_commits)->toBe(2)
        ->and($child->refresh()->pr_merged_at)->not->toBeNull()
        ->and($child->status->value)->toBe('success')
        ->and($review->refresh()->pr_merged_at)->not->toBeNull()
        ->and($review->pr_closed_at)->not->toBeNull();

    $event = outcomeEvent('pr.merged');
    expect($event->yak_task_id)->toBe($root->id)
        ->and($event->properties)->toMatchArray(['via' => 'reconcile', 'pr_number' => 9, 'follow_ups' => 1, 'human_commits' => 2, 'reviews' => 1, 'request_to_outcome_ms' => 3 * 86_400_000])
        ->and($event->duration_ms)->toBe(2 * 86_400_000);
});

it('records the outcome of a pull request that was open for months', function (bool $merged, string $event) {
    Queue::fake();
    $this->freezeSecond();
    $task = YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/widgets/pull/10', 'pr_number' => 10, 'pr_opened_at' => now()->subDays(90)]);

    app(RecordPullRequestOutcome::class)->record($task->pr_url, merged: $merged);

    expect(outcomeEvent($event)->duration_ms)->toBe(90 * 86_400_000);
})->with([[true, 'pr.merged'], [false, 'pr.closed']]);

it('records a pull request closed without a merge as closed', function () {
    Queue::fake();
    $task = YakTask::factory()->awaitingCi()->create(['pr_url' => 'https://github.com/acme/widgets/pull/8', 'pr_number' => 8]);
    $review = PrReview::factory()->create(['pr_url' => $task->pr_url]);

    app(RecordPullRequestOutcome::class)->record($task->pr_url, merged: false);

    expect($task->refresh()->pr_closed_at)->not->toBeNull()
        ->and($task->pr_merged_at)->toBeNull()
        ->and($task->status->value)->toBe('awaiting_ci')
        ->and($review->refresh()->pr_merged_at)->toBeNull()
        ->and(outcomeEvent('pr.closed')->properties['via'])->toBe('webhook')
        ->and(TelemetryEvent::where('name', 'pr.merged')->count())->toBe(0);
});

it('records nothing for a pull request Yak does not know', function (string $url) {
    expect(app(RecordPullRequestOutcome::class)->record($url, merged: false))->toBeFalse()
        ->and(TelemetryEvent::count())->toBe(0);
})->with(['https://github.com/x/y/pull/1', '']);

it('catches up on a merge the webhook missed and counts the commits of people on open ones', function () {
    connectGitHubForOutcomes();
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    $pullRequest = fn (int $number, array $attributes = []): YakTask => YakTask::factory()->success()->create(['repo' => 'acme/widgets', 'pr_url' => "https://github.com/acme/widgets/pull/{$number}", 'pr_number' => $number, ...$attributes]);
    $merged = $pullRequest(1);
    $open = $pullRequest(2);
    $recentlyChecked = $pullRequest(3, ['pr_state_checked_at' => now()]);
    $reviewed = PrReview::factory()->create(['repo' => 'acme/gadgets', 'pr_number' => 4, 'pr_url' => 'https://github.com/acme/gadgets/pull/4']);
    Queue::fake();
    Http::fake([
        'api.github.com/repos/acme/widgets/pulls/1/commits*' => Http::response([
            ['author' => ['login' => 'yak-bot[bot]'], 'commit' => ['author' => ['email' => 'yak@noreply.github.com']]],
            ['author' => ['login' => 'alex'], 'commit' => ['author' => ['email' => 'm@example.com']]],
        ]),
        'api.github.com/repos/acme/widgets/pulls/1' => Http::response(closedPullRequest(merged: true)),
        'api.github.com/repos/acme/widgets/pulls/2/commits*' => Http::response([
            ['author' => null, 'commit' => ['author' => ['email' => 'someone@example.com']]],
            ['author' => null, 'commit' => ['author' => ['email' => 'yak@noreply.github.com']]],
            ['author' => ['login' => 'alex'], 'commit' => ['author' => ['email' => 'm@example.com'], 'committer' => ['email' => 'yak@noreply.github.com']]],
        ]),
        'api.github.com/repos/acme/widgets/pulls/2' => Http::response(['state' => 'open', 'merged' => false]),
        'api.github.com/repos/acme/gadgets/pulls/4' => Http::response(closedPullRequest(merged: false)),
        'api.github.com/app' => Http::response([]),
    ]);

    $this->artisan('yak:reconcile-pr-state')->expectsOutputToContain('Checked 2 open PR(s); recorded 2 newly merged/closed.')->assertSuccessful();

    expect($merged->refresh()->pr_merged_at)->not->toBeNull()
        ->and($merged->human_commits)->toBe(1)
        ->and($open->refresh()->pr_merged_at)->toBeNull()
        ->and($open->human_commits)->toBe(1)
        ->and($open->pr_state_checked_at)->not->toBeNull()
        ->and($recentlyChecked->refresh()->human_commits)->toBeNull()
        ->and($reviewed->refresh()->pr_closed_at)->not->toBeNull()
        ->and($reviewed->pr_merged_at)->toBeNull()
        ->and(outcomeEvent('pr.merged')->properties['via'])->toBe('reconcile');
});

it('records an extra repository pull request that merged and closes the thread', function () {
    connectGitHubForOutcomes();
    $thread = Thread::factory()->create();
    $primary = ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/widgets', 'pull_request_number' => 1, 'pull_request_url' => 'https://github.com/acme/widgets/pull/1', 'pull_request_state' => 'merged']);
    $extra = ThreadRepository::factory()->changes()->withPullRequest(7)->for($thread)->create(['repo' => 'acme/gadgets']);
    $stillOpen = ThreadRepository::factory()->changes()->withPullRequest(8)->create(['repo' => 'acme/gadgets']);
    $failing = ThreadRepository::factory()->changes()->withPullRequest(9)->create(['repo' => 'acme/gadgets']);
    Http::fake([
        'api.github.com/repos/acme/gadgets/pulls/7' => Http::response(closedPullRequest(merged: true)),
        'api.github.com/repos/acme/gadgets/pulls/8' => Http::response(['state' => 'open']),
        'api.github.com/repos/acme/gadgets/pulls/9' => Http::response('boom', 500),
        'api.github.com/app' => Http::response([]),
    ]);

    $this->artisan('yak:reconcile-pr-state')->assertSuccessful();

    expect($extra->refresh()->pull_request_state)->toBe('merged')
        ->and($primary->refresh()->pull_request_state)->toBe('merged')
        ->and($thread->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($stillOpen->refresh()->pull_request_state)->toBe('open')
        ->and($failing->refresh()->pull_request_state)->toBe('open');
});

it('reports a pull request that fails to record and still handles the rest', function () {
    connectGitHubForOutcomes();
    Exceptions::fake();
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    $broken = YakTask::factory()->success()->create(['repo' => 'acme/widgets', 'pr_url' => 'https://github.com/acme/widgets/pull/1', 'pr_number' => 1, 'pr_state_checked_at' => null]);
    YakTask::factory()->success()->create(['repo' => 'acme/widgets', 'pr_url' => 'https://github.com/acme/widgets/pull/2', 'pr_number' => 2, 'pr_state_checked_at' => now()->subDay()]);
    $brokenRow = ThreadRepository::factory()->changes()->withPullRequest(3)->create(['repo' => 'acme/gadgets', 'pull_request_url' => 'https://github.com/acme/gadgets/pull/3']);
    $this->mock(RecordPullRequestOutcome::class, fn ($mock) => $mock->shouldReceive('record')->andReturnUsing(fn (string $prUrl): bool => match ($prUrl) {
        'https://github.com/acme/widgets/pull/2' => true,
        default => throw new RuntimeException("record failed for {$prUrl}"),
    }));
    Http::fake([
        'api.github.com/repos/acme/widgets/pulls/*/commits*' => Http::response([]),
        'api.github.com/repos/acme/widgets/pulls/*' => Http::response(closedPullRequest(merged: true)),
        'api.github.com/repos/acme/gadgets/pulls/3' => Http::response(closedPullRequest(merged: false)),
        'api.github.com/app' => Http::response([]),
    ]);

    $this->artisan('yak:reconcile-pr-state')->expectsOutputToContain('Checked 2 open PR(s); recorded 1 newly merged/closed.')->assertSuccessful();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'record failed for https://github.com/acme/widgets/pull/1');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'record failed for https://github.com/acme/gadgets/pull/3');
    expect($broken->refresh()->pr_state_checked_at)->not->toBeNull()
        ->and($brokenRow->refresh()->pull_request_state)->toBe('open');
});

it('asks GitHub nothing when the catching up is off or GitHub is not set up', function () {
    YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/widgets/pull/1', 'pr_number' => 1]);

    config(['yak.telemetry.reconcile_pr_state' => false]);
    $this->artisan('yak:reconcile-pr-state')->doesntExpectOutputToContain('Checked')->assertSuccessful();

    config(['yak.telemetry.reconcile_pr_state' => true, 'yak.channels.github.installation_id' => 0]);
    $this->artisan('yak:reconcile-pr-state')->expectsOutputToContain('nothing to reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('records follow-ups and steering messages as used features', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $root = YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/widgets/pull/5', 'source' => 'slack']);
    $running = YakTask::factory()->running()->create(['source' => 'linear']);

    $child = app(FollowUpTaskFactory::class)->create($root, 'please also fix the tests', 'github', 'alex');
    PendingSteeringMessage::queueFor($running, 'also bump the version', 'dashboard');

    $events = TelemetryEvent::where('name', 'feature.used')->orderBy('id')->get();
    expect($events->map(fn (TelemetryEvent $event): array => [$event->yak_task_id, $event->source])->all())->toBe([[$child?->id, 'github'], [$running->id, 'dashboard']])
        ->and($events[0]->properties)->toMatchArray(['feature' => 'follow_up', 'round' => 1, 'root_task_id' => $root->id])
        ->and($events[1]->properties)->toMatchArray(['feature' => 'steering', 'status' => 'running']);
});

it('records a CI result, timed from the end of the last agent run', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->create(['slug' => 'acme/widgets', 'ci_system' => 'github_actions']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'acme/widgets', 'attempts' => 1]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'agent_finished_at' => now()->subMinutes(4)]);
    config(['yak.max_attempts' => 2]);

    (new ProcessCIResultJob($task, passed: false, output: 'tests failed'))->handle();

    $event = outcomeEvent('ci.result');
    expect($event->properties)->toMatchArray(['passed' => false, 'attempts' => 1, 'synthetic' => false])
        ->and($event->duration_ms)->toBe(4 * 60_000)
        ->and($task->refresh()->status->value)->toBe('retrying');
});
