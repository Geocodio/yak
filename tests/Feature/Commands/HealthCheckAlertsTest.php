<?php

use App\Services\HealthCheck\HealthCheck;
use App\Services\HealthCheck\HealthResult;
use App\Services\HealthCheck\HealthSection;
use App\Services\HealthCheck\Registry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test-token',
        'yak.channels.slack.signing_secret' => 'test-secret',
        'yak.channels.slack.alert_channel' => 'C0ALERTS',
    ]);
});

/**
 * Stands in for the real checks: each name is a check, true when it passes.
 *
 * @param  array<string, bool>  $checks
 */
function healthChecksAre(array $checks): void
{
    $fakes = [];
    foreach ($checks as $name => $isHealthy) {
        $fakes[] = new class($name, $isHealthy) implements HealthCheck
        {
            public function __construct(private string $checkName, private bool $isHealthy) {}

            public function id(): string
            {
                return $this->checkName;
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
                return $this->isHealthy ? HealthResult::ok('up') : HealthResult::error("{$this->checkName} down");
            }
        };
    }
    test()->mock(Registry::class)->shouldReceive('all')->andReturn($fakes);
}

/** One run of the scheduler for each list of checks. */
function runHealthChecks(array ...$runs): void
{
    foreach ($runs as $checks) {
        healthChecksAre($checks);
        test()->artisan('yak:healthcheck')->assertExitCode(in_array(false, $checks, true) ? 1 : 0);
    }
}

/** @return list<string> */
function slackTexts(): array
{
    return Http::recorded()->map(fn (array $pair): string => $pair[0]['text'])->all();
}

function fakeHealthAlertPosts(): void
{
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);
}

it('posts an outage after two failures in a row, with what is queued, and then the recovery', function () {
    fakeHealthAlertPosts();
    Queue::fake();
    Queue::pushOn('yak-claude', new stdClass);
    Queue::pushOn('yak-claude', new stdClass);
    Queue::pushOn('yak-one-shots', new stdClass);

    runHealthChecks(['Linear' => false]);
    Http::assertNothingSent();

    runHealthChecks(['Linear' => false], ['Linear' => false]);
    expect(slackTexts())->toBe([":warning: *Yak Health Check Failed*\n• *Linear*: Linear down\n\n*Agent jobs queued:* 3"]);
    Http::assertSent(fn (Request $request): bool => $request['channel'] === 'C0ALERTS' && $request->hasHeader('Authorization', 'Bearer xoxb-test-token'));

    runHealthChecks(['Linear' => true], ['Linear' => true]);
    expect(slackTexts())->toHaveCount(2)
        ->and(slackTexts()[1])->toBe(':white_check_mark: *Yak Health Check Recovered*');
});

it('does not alert for failures that are not in a row', function () {
    fakeHealthAlertPosts();

    runHealthChecks(['Linear' => false], ['Linear' => true], ['Linear' => false]);

    Http::assertNothingSent();
});

it('alerts a newly failing check and claims no recovery while another still fails', function () {
    fakeHealthAlertPosts();

    runHealthChecks(['A' => false], ['A' => false]);
    runHealthChecks(['A' => false, 'B' => false], ['A' => false, 'B' => false]);
    expect(slackTexts())->toHaveCount(2)
        ->and(slackTexts()[1])->toContain('B down')
        ->and(slackTexts()[1])->not->toContain('A down');

    runHealthChecks(['A' => true, 'B' => false]);
    Http::assertSentCount(2);
    runHealthChecks(['A' => true, 'B' => true]);
    Http::assertSentCount(3);
});

it('alerts a flapping check once a day and a lasting outage again the next day', function () {
    fakeHealthAlertPosts();

    foreach (range(1, 3) as $flap) {
        runHealthChecks(['A' => false], ['A' => false], ['A' => true]);
    }
    Http::assertSentCount(2);

    $this->travel(23)->hours();
    runHealthChecks(['A' => false], ['A' => false]);
    Http::assertSentCount(2);

    $this->travel(2)->hours();
    runHealthChecks(['A' => false], ['A' => false]);
    Http::assertSentCount(3);
});

it('tries the alert again when Slack rejects the post', function () {
    Http::fakeSequence('slack.com/api/chat.postMessage')->push(['ok' => false, 'error' => 'channel_not_found'])->push(['ok' => true]);

    runHealthChecks(['A' => false], ['A' => false], ['A' => false], ['A' => false]);

    Http::assertSentCount(2);
});

it('posts nothing without an alert channel or without Slack', function (string $missing) {
    config([$missing => null]);

    runHealthChecks(['A' => false], ['A' => false]);

    Http::assertNothingSent();
})->with(['yak.channels.slack.alert_channel', 'yak.channels.slack.bot_token']);

it('still posts when the queue cannot be read', function () {
    fakeHealthAlertPosts();
    Queue::shouldReceive('size')->andThrow(new RedisException('Connection refused'));

    runHealthChecks(['A' => false], ['A' => false]);

    expect(slackTexts()[0])->toContain('*Agent jobs queued:* unknown');
});

it('exits successfully on a failing check with --exit-zero, as the scheduler runs it', function () {
    healthChecksAre(['A' => false]);

    $this->artisan('yak:healthcheck', ['--exit-zero' => true])->assertSuccessful();
});
