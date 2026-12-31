<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use App\Support\Docs;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    Process::fake(['pgrep *' => Process::result(output: '12345')]);
    config([
        'yak.channels.slack.bot_token' => 'xoxb',
        'yak.channels.slack.signing_secret' => 'sig',
        'yak.channels.linear.webhook_secret' => null,
        'yak.channels.sentry.auth_token' => null,
        'yak.channels.drone.url' => null,
        'yak.channels.email.inbound_secret' => null,
        'yak.channels.github.app_id' => null,
    ]);
});

it('shows the checks, answers the quick ones at once and queues the slow ones', function () {
    $this->actingAs(User::factory()->create())->get(route('health'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Health/Index')
            ->has('systemChecks', 12)
            ->where('systemChecks.0', ['id' => 'queue-worker', 'name' => 'Queue Worker', 'docsUrl' => Docs::url('troubleshooting')])
            ->where('systemChecks.1.docsUrl', null)
            ->has('channelChecks', 2)
            ->where('channelChecks.0.id', 'slack')
            ->where('channelChecks.1.id', 'slack-interactivity')
            ->where('systemResults.queue-worker.state', 'ready')
            ->where('systemResults.queue-worker.data.status', 'ok')
            ->where('systemResults.queue-worker.data.message', 'Running, PID 12345')
            ->where('systemResults.incus-daemon.state', 'loading')
            ->where('systemResults.disk-space.state', 'loading')
            ->where('channelResults.slack.state', 'loading')
            ->where('channelResults.slack.data', null));

    Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->key === 'health:check:slack');
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'incus'));
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'df '));
});

it('runs a queued check in its job and shows the stored result', function () {
    $this->actingAs(User::factory()->create())->get(route('health'));
    Process::fake(['incus *' => Process::result(output: 'yak-base')]);

    Queue::pushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->key === 'health:check:incus-daemon')->sole()->handle();

    $this->get(route('health'))->assertInertia(fn (Assert $page) => $page
        ->where('systemResults.incus-daemon.state', 'ready')
        ->where('systemResults.incus-daemon.data.status', 'ok'));
});

it('keeps a quick result for a minute, and runs it again when someone asks', function (Closure $ask) {
    $this->actingAs(User::factory()->create())->get(route('health'));
    Process::fake(['pgrep *' => Process::result(exitCode: 1)]);
    $status = fn (string $expected) => $this->get(route('health'))->assertInertia(fn (Assert $page) => $page->where('systemResults.queue-worker.data.status', $expected));

    $this->travel(59)->seconds();
    $status('ok');

    $ask($this);
    $status('fail');
})->with([
    'a minute passes' => [fn ($test) => $test->travel(2)->seconds()],
    'refresh all' => [fn ($test) => $test->post(route('health.refresh'))->assertRedirect()],
    'refresh one' => [fn ($test) => $test->post(route('health.check.refresh', ['check' => 'queue-worker']))->assertRedirect()],
]);

it('keeps a slow result on screen while it is checked again', function () {
    RemoteRead::put('health:check:incus-daemon', ['status' => 'ok', 'message' => 'Running', 'checkedAgo' => null, 'actionLabel' => null, 'actionUrl' => null]);

    $this->actingAs(User::factory()->create())->post(route('health.refresh'))->assertRedirect();

    $this->get(route('health'))->assertInertia(fn (Assert $page) => $page
        ->where('systemResults.incus-daemon.state', 'refreshing')
        ->where('systemResults.incus-daemon.data.message', 'Running'));
});

it('answers 404 for a check that does not exist', function () {
    $this->actingAs(User::factory()->create())->post(route('health.check.refresh', ['check' => 'nope']))->assertNotFound();
});

it('sends guests to the login', function () {
    $this->get(route('health'))->assertRedirect(route('login'));
    $this->post(route('health.refresh'))->assertRedirect(route('login'));
    $this->post(route('health.check.refresh', ['check' => 'queue-worker']))->assertRedirect(route('login'));

    Process::assertNothingRan();
});

it('serves no metrics to guests', function () {
    $this->get('/prometheus')->assertNotFound();
    $this->get('/queue-metrics/workers')->assertForbidden();
    $this->get('/queue-metrics/prometheus')->assertForbidden();
});
