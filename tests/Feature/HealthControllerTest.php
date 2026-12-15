<?php

use App\DataTransferObjects\HealthResultData;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\User;
use App\Services\HealthCheck\Registry;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\SerializableClosure\SerializableClosure;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Process::fake([
        'pgrep *' => Process::result(output: '12345'),
        '*ls-remote*' => Process::result(output: 'abc123 HEAD'),
        'claude *' => Process::result(output: 'claude v1.0.0'),
    ]);

    // Disable all channels by default; individual tests enable what they need
    config([
        'yak.channels.slack.bot_token' => null,
        'yak.channels.slack.signing_secret' => null,
        'yak.channels.linear.webhook_secret' => null,
        'yak.channels.sentry.auth_token' => null,
        'yak.channels.sentry.webhook_secret' => null,
        'yak.channels.sentry.org_slug' => null,
        'yak.channels.drone.url' => null,
        'yak.channels.drone.token' => null,
        'yak.channels.github.app_id' => null,
        'yak.channels.github.private_key' => null,
        'yak.channels.github.webhook_secret' => null,
    ]);
});

it('renders the health page with system and channel checks', function () {
    $this->get(route('health'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Health/Index')
            ->has('systemChecks', 12)
            ->where('channelChecks', []));
});

it('includes only enabled channels in channelChecks', function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb',
        'yak.channels.slack.signing_secret' => 'sig',
    ]);

    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('channelChecks', 2)
            ->where('channelChecks.0.id', 'slack')
            ->where('channelChecks.1.id', 'slack-interactivity'));
});

it('answers a check that only looks at this process inline and caches it for 60 seconds', function () {
    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('systemResults.queue-worker.state', 'ready')
            ->where('systemResults.queue-worker.data.status', 'ok')
            ->where('systemResults.queue-worker.data.message', 'Running, PID 12345'));

    Process::fake(['pgrep *' => Process::result(exitCode: 1)]);

    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page->where('systemResults.queue-worker.data.message', 'Running, PID 12345'));
});

it('queues the slow checks and runs none of them in the request', function () {
    Queue::fake();
    Process::fake();
    Http::preventStrayRequests();
    config(['yak.channels.slack.bot_token' => 'xoxb', 'yak.channels.slack.signing_secret' => 'sig']);

    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('systemResults.incus-daemon.state', 'loading')
            ->where('systemResults.disk-space.state', 'loading')
            ->where('channelResults.slack.state', 'loading')
            ->where('channelResults.slack.data', null));

    Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->key === 'health:check:slack');
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'incus') || str_contains((string) $process->command, 'df '));
});

it('runs a queued check in the job and shows the stored result', function () {
    Process::fake(['incus *' => Process::result(output: 'yak-base'), '*' => Process::result(output: '')]);

    (new RefreshRemoteReadJob('health:check:incus-daemon', new SerializableClosure(static fn (): array => HealthResultData::from(app(Registry::class)->get('incus-daemon')->run())->toArray()), RemoteAudience::forUser(1)))->handle();

    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('systemResults.incus-daemon.state', 'ready')
            ->where('systemResults.incus-daemon.data.status', 'ok'));
});

it('refresh all keeps the shown results and marks them due', function () {
    Queue::fake();
    $this->get(route('health'));
    expect(Cache::get('health:check:queue-worker'))->not->toBeNull();
    RemoteRead::put('health:check:incus-daemon', ['status' => 'ok', 'message' => 'Running', 'checkedAgo' => null, 'actionLabel' => null, 'actionUrl' => null]);

    $this->post(route('health.refresh'))->assertRedirect();

    expect(Cache::get('health:check:queue-worker'))->toBeNull();
    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('systemResults.incus-daemon.state', 'refreshing')
            ->where('systemResults.incus-daemon.data.message', 'Running'));
});

it('refresh one re-runs an inline check', function () {
    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page->where('systemResults.queue-worker.data.status', 'ok'));

    Process::fake(['pgrep *' => Process::result(exitCode: 1)]);

    $this->post(route('health.check.refresh', ['check' => 'queue-worker']))->assertRedirect();

    $this->get(route('health'))
        ->assertInertia(fn (Assert $page) => $page->where('systemResults.queue-worker.data.status', 'fail'));
});

it('requires authentication', function () {
    auth()->logout();

    $this->get(route('health'))->assertRedirect(route('login'));
});
