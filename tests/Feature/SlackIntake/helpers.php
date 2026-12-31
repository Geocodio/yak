<?php

use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Thread;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

const SLACK_INTAKE_SECRET = 'intake-signing-secret';

/** Enables the Slack channel, runs webhook jobs at once and fakes every other job. */
function slackIntakeBoot(string $verdict = 'respond'): void
{
    fakeSlackReplyCheck($verdict);
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => SLACK_INTAKE_SECRET]);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);
}

/** @param array<string, mixed> $first answers that win over the plain "ok" of every other Slack call */
function slackIntakeHttp(array $first = []): void
{
    Http::fake([...$first, 'slack.com/*' => Http::response(['ok' => true])]);
}

function slackIntakePost(string $body): TestResponse
{
    $headers = signSlackPayload($body, SLACK_INTAKE_SECRET);

    return test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

/**
 * An event from Slack; without overrides a mention of Yak at the top of channel C123.
 *
 * @param  array<string, mixed>  $event
 */
function slackIntakeEvent(string $text, array $event = []): string
{
    return (string) json_encode([
        'type' => 'event_callback',
        'event_id' => 'Ev' . Str::random(10),
        'event' => ['type' => 'app_mention', 'text' => "<@U_BOT_ID> {$text}", 'channel' => 'C123', 'ts' => '111.222', 'user' => 'U_USER', ...$event],
    ]);
}

/**
 * A top-level direct message to Yak.
 *
 * @param  array<string, mixed>  $event
 */
function slackIntakeDirect(string $text, array $event = []): string
{
    return slackIntakeEvent($text, ['type' => 'message', 'channel_type' => 'im', 'text' => $text, 'channel' => 'D123', ...$event]);
}

/**
 * A reply of U_REPLY_USER in the Slack thread C123 / 111.222.
 *
 * @param  array<string, mixed>  $event
 */
function slackIntakeReply(string $text, array $event = []): TestResponse
{
    return slackIntakePost(slackThreadReplyPayload($text, $event['channel'] ?? 'C123', '111.222', ['event' => $event]));
}

/** @param array<string, mixed> $event */
function slackIntakeMention(string $text, array $event = []): TestResponse
{
    return slackIntakePost(slackIntakeEvent($text, ['thread_ts' => '111.222', 'ts' => '2000.000001', 'user' => 'U_REPLY_USER', ...$event]));
}

/**
 * A task in the Slack thread C123 / 111.222.
 *
 * @param  array<string, mixed>  $attributes
 */
function slackIntakeTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222', 'repo' => 'acme/web', 'pr_url' => null, ...$attributes]);
}

/**
 * The same, inside a Yak thread that a turn can run in.
 *
 * @param  array<string, mixed>  $attributes
 */
function slackIntakeThreadTask(array $attributes = []): YakTask
{
    /** @var Thread $thread */
    [$thread] = threadWithTask();

    return slackIntakeTask(['thread_id' => $thread->id, ...$attributes]);
}

/** @return Builder<YakTask> the tasks of the Slack thread, without the one a Yak thread came with */
function slackIntakeTasks(): Builder
{
    return YakTask::query()->where('slack_thread_ts', '111.222');
}

/** @return list<Request> the requests to one Slack method */
function slackIntakeSent(string $method): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), "slack.com/api/{$method}"))->map(fn (array $pair): Request => $pair[0])->values()->all();
}
