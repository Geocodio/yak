<?php

use App\Models\ClaudeAccount;
use App\Services\HealthCheck\HealthCheck;
use App\Services\HealthCheck\HealthResult;
use App\Services\HealthCheck\HealthSection;
use App\Services\HealthCheck\Registry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/**
 * A single controllable check, swapped in for the real registry so a test
 * can drive the command through a failing/recovering sequence without
 * depending on the real system checks.
 */
function fakeHealthCheck(callable $result, string $id = 'claude-accounts', string $name = 'Claude accounts'): HealthCheck
{
    return new class($result, $id, $name) implements HealthCheck
    {
        public function __construct(private $result, private string $checkId, private string $checkName) {}

        public function id(): string
        {
            return $this->checkId;
        }

        public function name(): string
        {
            return $this->checkName;
        }

        public function section(): HealthSection
        {
            return HealthSection::System;
        }

        public function run(): HealthResult
        {
            return ($this->result)();
        }
    };
}

function bindHealthCheckRegistry(HealthCheck ...$checks): void
{
    $registry = Mockery::mock(Registry::class);
    $registry->shouldReceive('all')->andReturn($checks);
    app()->instance(Registry::class, $registry);
}

beforeEach(function () {
    ClaudeAccount::factory()->system()->create();

    Process::fake([
        'pgrep *' => Process::result(output: '12345'),
        'claude --version' => Process::result(output: 'claude v1.0.0'),
        '*claude --model claude-haiku-4-5*' => Process::result(output: 'ok'),
        'incus list*' => Process::result(output: 'task-1'),
        'incus snapshot list*' => Process::result(output: 'ready,2026-04-15'),
    ]);

    Http::fake([
        'api.github.com/repos/*' => Http::response(['name' => 'repo']),
        'api.github.com/app/installations/*' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
    ]);

    Redis::shouldReceive('connection->ping')->andReturn(true);

    // Disable channel healthchecks by default; individual tests enable Slack if needed
    config([
        'yak.channels.slack.bot_token' => null,
        'yak.channels.slack.signing_secret' => null,
        'yak.channels.slack.alert_channel' => 'C0ALERTS',
    ]);
});

test('healthcheck command passes when all checks are healthy', function () {
    $this->artisan('yak:healthcheck')
        ->assertSuccessful();
});

test('healthcheck command fails when checks are unhealthy', function () {
    Process::fake([
        'pgrep *' => Process::result(exitCode: 1),
        '*claude *' => Process::result(output: 'claude v1.0.0'),
    ]);

    $this->artisan('yak:healthcheck')
        ->assertFailed();
});

test('healthcheck command exits successfully on failing checks with --exit-zero', function () {
    Process::fake([
        'pgrep *' => Process::result(exitCode: 1),
        '*claude *' => Process::result(output: 'claude v1.0.0'),
    ]);

    $this->artisan('yak:healthcheck', ['--exit-zero' => true])
        ->assertSuccessful();
});

test('scheduled healthcheck does not exit non-zero on failing checks', function () {
    $event = collect(app(Schedule::class)->events())->first(
        fn ($event) => str_contains($event->command ?? '', 'yak:healthcheck')
    );

    expect($event->command)->toContain('--exit-zero');
});

test('healthcheck command posts to slack on failure when configured', function () {
    Process::fake([
        'pgrep *' => Process::result(exitCode: 1),
        '*claude *' => Process::result(output: 'claude v1.0.0'),
    ]);

    config([
        'yak.channels.slack.bot_token' => 'xoxb-test-token',
        'yak.channels.slack.signing_secret' => 'test-secret',
    ]);

    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'team' => 'Yak', 'user' => 'yak-bot']),
        'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);

    $this->artisan('yak:healthcheck')
        ->assertFailed();
    $this->artisan('yak:healthcheck')
        ->assertFailed();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'chat.postMessage')
            && str_contains($request['text'], 'Health Check Failed');
    });
});

test('healthcheck command skips slack when not configured', function () {
    Process::fake([
        'pgrep *' => Process::result(exitCode: 1),
        '*claude *' => Process::result(output: 'claude v1.0.0'),
    ]);

    Http::fake();

    $this->artisan('yak:healthcheck')
        ->assertFailed();

    Http::assertNothingSent();
});

test('healthcheck command is scheduled every 15 minutes', function () {
    $schedule = app(Schedule::class);
    $events = collect($schedule->events())->filter(
        fn ($event) => str_contains($event->command ?? '', 'yak:healthcheck')
    );

    expect($events)->toHaveCount(1);
    expect($events->first()->expression)->toBe('*/15 * * * *');
});

test('healthcheck command posts once per outage and once on recovery', function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test-token',
        'yak.channels.slack.signing_secret' => 'test-secret',
    ]);

    Http::fake([
        'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);

    Cache::flush();

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down')));

    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertSentCount(1);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::ok('Authenticated')));

    $this->artisan('yak:healthcheck')->assertExitCode(0);

    Http::assertSentCount(2);

    Http::assertSent(function ($request) {
        return str_contains($request['text'], 'Recovered');
    });
});

test('healthcheck command includes the agent queue count and the runbook in the alert', function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test-token',
        'yak.channels.slack.signing_secret' => 'test-secret',
    ]);

    Http::fake([
        'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);

    Cache::flush();

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down')));

    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertSent(fn ($request) => str_contains($request['text'], 'Agent jobs queued:'));
});

test('healthcheck command alerts on a newly-failing check without a false recovery for the rest', function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test-token',
        'yak.channels.slack.signing_secret' => 'test-secret',
    ]);

    Http::fake([
        'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);

    Cache::flush();

    $checkA = fakeHealthCheck(fn () => HealthResult::error('A down'), id: 'check-a', name: 'Check A');
    $checkB = fakeHealthCheck(fn () => HealthResult::error('B down'), id: 'check-b', name: 'Check B');
    $checkAOk = fakeHealthCheck(fn () => HealthResult::ok('A up'), id: 'check-a', name: 'Check A');
    $checkBOk = fakeHealthCheck(fn () => HealthResult::ok('B up'), id: 'check-b', name: 'Check B');

    // Runs 1-2: only A fails — one post once A has failed twice.
    bindHealthCheckRegistry($checkA);
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    Http::assertSentCount(1);

    // Runs 3-4: A still down, B newly fails — a second post, for B's onset.
    bindHealthCheckRegistry($checkA, $checkB);
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    Http::assertSentCount(2);

    // Run 5: A clears but B is still down — no post, and definitely no
    // recovery claim while B is still failing.
    bindHealthCheckRegistry($checkAOk, $checkB);
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    Http::assertSentCount(2);

    // Run 6: B clears too — the outage is actually over, recovery post.
    bindHealthCheckRegistry($checkAOk, $checkBOk);
    $this->artisan('yak:healthcheck')->assertExitCode(0);
    Http::assertSentCount(3);
});

function enableHealthCheckSlack(): void
{
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test-token',
        'yak.channels.slack.signing_secret' => 'test-secret',
    ]);

    Cache::flush();
}

test('healthcheck command posts the alert to the configured channel', function () {
    enableHealthCheckSlack();

    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down')));

    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertSent(fn ($request) => $request['channel'] === 'C0ALERTS');
});

test('healthcheck command alerts a flapping check at most once per day', function () {
    enableHealthCheckSlack();

    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);

    $failing = fakeHealthCheck(fn () => HealthResult::error('down'));
    $healthy = fakeHealthCheck(fn () => HealthResult::ok('Authenticated'));

    foreach (range(1, 3) as $flap) {
        bindHealthCheckRegistry($failing);
        $this->artisan('yak:healthcheck')->assertExitCode(1);
        $this->artisan('yak:healthcheck')->assertExitCode(1);

        bindHealthCheckRegistry($healthy);
        $this->artisan('yak:healthcheck')->assertExitCode(0);
    }

    // One failure alert and one recovery message for the whole day.
    Http::assertSentCount(2);
});

test('healthcheck command re-alerts a check that is still failing a day later', function () {
    enableHealthCheckSlack();

    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down')));

    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    $this->travel(23)->hours();
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertSentCount(1);

    $this->travel(2)->hours();
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertSentCount(2);
});

test('healthcheck command retries the alert when slack rejects the post', function () {
    enableHealthCheckSlack();

    Http::fakeSequence('slack.com/api/chat.postMessage')
        ->push(['ok' => false, 'error' => 'channel_not_found'])
        ->push(['ok' => true]);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down')));

    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertSentCount(2);
});

test('healthcheck command skips slack when no alert channel is set', function () {
    enableHealthCheckSlack();
    config(['yak.channels.slack.alert_channel' => null]);

    Http::fake();

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down')));

    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertNothingSent();
});

test('healthcheck command does not alert on a single transient failure', function () {
    enableHealthCheckSlack();

    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down'), id: 'linear', name: 'Linear'));
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::ok('up'), id: 'linear', name: 'Linear'));
    $this->artisan('yak:healthcheck')->assertExitCode(0);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down'), id: 'linear', name: 'Linear'));
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertNothingSent();
});

test('healthcheck command leaves out the claude runbook when claude auth is healthy', function () {
    enableHealthCheckSlack();

    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);

    bindHealthCheckRegistry(fakeHealthCheck(fn () => HealthResult::error('down'), id: 'linear', name: 'Linear'));

    $this->artisan('yak:healthcheck')->assertExitCode(1);
    $this->artisan('yak:healthcheck')->assertExitCode(1);

    Http::assertSent(fn ($request) => str_contains($request['text'], 'Linear')
        && ! str_contains($request['text'], 'yak-claude-login'));
});

test('healthcheck command still posts to slack when the queue cannot be read', function () {
    Process::fake([
        'pgrep *' => Process::result(exitCode: 1),
        '*claude *' => Process::result(output: 'claude v1.0.0'),
    ]);

    config([
        'yak.channels.slack.bot_token' => 'xoxb-test-token',
        'yak.channels.slack.signing_secret' => 'test-secret',
    ]);

    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'team' => 'Yak', 'user' => 'yak-bot']),
        'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);

    Queue::shouldReceive('size')->andThrow(new RedisException('Connection refused'));

    $this->artisan('yak:healthcheck')->assertFailed();
    $this->artisan('yak:healthcheck')->assertFailed();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage')
        && str_contains($request['text'], 'Agent jobs queued:* unknown'));
});
