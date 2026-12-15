<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CoOwnerRequest;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    fakeSlackReplyCheck();
    config()->set('yak.channels.slack', [
        'driver' => 'slack',
        'bot_token' => 'xoxb-test-token',
        'signing_secret' => 'test-slack-signing-secret',
    ]);

    (new ChannelServiceProvider(app()))->boot();
});

/*
|--------------------------------------------------------------------------
| Follow-up thread reply on open-PR task
|--------------------------------------------------------------------------
*/

it('creates a follow-up when a thread reply arrives on a task with an open PR', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->success()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'branch_name' => 'yak/x',
    ]);

    $body = slackThreadReplyPayload('Please also add a test', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Queue::assertPushed(RunFollowUpJob::class, function (RunFollowUpJob $job) use ($task) {
        return $job->task->parent_task_id === $task->id;
    });
});

/*
|--------------------------------------------------------------------------
| Bot message in an open-PR thread is ignored
|--------------------------------------------------------------------------
*/

it('ignores bot messages in an open-PR thread', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    YakTask::factory()->success()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'branch_name' => 'yak/x',
    ]);

    $body = slackThreadReplyPayload('bot reply text', 'C123', '111.222', [
        'event' => ['bot_id' => 'B_BOT'],
    ]);
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
});

it('ignores bot_message subtype in an open-PR thread', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    YakTask::factory()->success()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'branch_name' => 'yak/x',
    ]);

    $body = slackThreadReplyPayload('bot reply text', 'C123', '111.222', [
        'event' => ['subtype' => 'bot_message'],
    ]);
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
});

/*
|--------------------------------------------------------------------------
| Thread reply while the task is still running → queued as a steering message
|--------------------------------------------------------------------------
*/

it('queues a steering message when a thread reply arrives while the task is still running', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->running()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
        'branch_name' => 'yak/x',
    ]);

    $body = slackThreadReplyPayload('Please also add a test', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
    expect(PendingSteeringMessage::where('root_task_id', $task->id)->where('text', 'Please also add a test')->exists())->toBeTrue();
});

it('a linked Slack person\'s reply during a run stores their user id', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $jonas = User::factory()->create(['name' => 'Jonas Lund', 'slack_user_id' => 'U_REPLY_USER']);
    $task = YakTask::factory()->running()->create(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222', 'branch_name' => 'yak/x']);

    $body = slackThreadReplyPayload('Please also add a test', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    expect(PendingSteeringMessage::where('root_task_id', $task->id)->sole()->author_user_id)->toBe($jonas->id);
});

it('queues a thread reply as Markdown with its author and a card that links back to it', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    config()->set('yak.channels.slack.workspace_url', 'https://acme.slack.com');
    Http::fake([
        'slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['profile' => ['display_name' => 'Sarah Chen', 'image_72' => 'https://avatars.slack-edge.com/sarah_72.png']]]),
        'slack.com/api/conversations.info*' => Http::response(['ok' => true, 'channel' => ['name' => 'eng-support']]),
        'slack.com/*' => Http::response(['ok' => true]),
    ]);

    $task = YakTask::factory()->running()->create(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);

    $body = slackThreadReplyPayload('<@U_REPLY_USER> see <https://example.com/logs|the logs> &amp; retry', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    $message = PendingSteeringMessage::where('root_task_id', $task->id)->sole();

    expect($message->text)->toBe('@Sarah Chen see [the logs](https://example.com/logs) & retry')
        ->and($message->author_name)->toBe('Sarah Chen')
        ->and($message->channel_card)->toBe([
            'channel' => 'slack',
            'url' => 'https://acme.slack.com/archives/C123/p1234567899999999?thread_ts=111.222&cid=C123',
            'reference' => '#eng-support',
            'title' => null,
            'avatarUrl' => 'https://avatars.slack-edge.com/sarah_72.png',
            'mentions' => ['Sarah Chen'],
        ]);
});

it('reacts with eyes to a thread reply it queues as a steering message', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    YakTask::factory()->running()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
    ]);

    $body = slackThreadReplyPayload('Update Cory too', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Http::assertSent(fn ($request) => $request->url() === 'https://slack.com/api/reactions.add'
        && $request['channel'] === 'C123'
        && $request['timestamp'] === '1234567899.999999'
        && $request['name'] === 'eyes');
});

/*
|--------------------------------------------------------------------------
| Thread reply with no matching task → ignored
|--------------------------------------------------------------------------
*/

it('ignores a thread reply in a thread with no matching Yak task', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $body = slackThreadReplyPayload('some reply', 'C_UNKNOWN', '999.999');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
});

/*
|--------------------------------------------------------------------------
| Thread reply on a merged-PR task → decline
|--------------------------------------------------------------------------
*/

it('posts a decline notification and dispatches no follow-up when the PR is already merged', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    YakTask::factory()->merged()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'branch_name' => 'yak/x',
    ]);

    $body = slackThreadReplyPayload('Can you add something?', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
    Queue::assertPushed(SendNotificationJob::class);
});

/*
|--------------------------------------------------------------------------
| Regression: awaiting_clarification still answers the pending question
|--------------------------------------------------------------------------
*/

it('still answers the pending question for awaiting-clarification tasks (regression)', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['Option A', 'Option B'])->toArray()])->create([
        'source' => 'slack',
        'slack_channel' => 'C_CLAR',
        'slack_thread_ts' => '777.888',
    ]);

    $body = slackThreadReplyPayload('Option A', 'C_CLAR', '777.888');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->id === $task->id);
    Queue::assertNotPushed(RunFollowUpJob::class);
});

it('records the Slack author name on a thread-reply follow-up', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    Http::fake([
        'slack.com/api/users.info*' => Http::response([
            'ok' => true,
            'user' => ['real_name' => 'Jonas Lund', 'profile' => ['display_name' => 'Jonas Lund']],
        ]),
    ]);

    $task = YakTask::factory()->success()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'branch_name' => 'yak/x',
    ]);

    $body = slackThreadReplyPayload('Please also add a test', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    expect(YakTask::where('parent_task_id', $task->id)->first()->author_name)->toBe('Jonas Lund');
});

it('a Slack thread reply on a finished research task creates a research follow-up', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->success()->create(['mode' => TaskMode::Research, 'pr_url' => null, 'repo' => 'research-repo', 'session_id' => 'sess_research', 'source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);

    $body = slackThreadReplyPayload('What about a circuit breaker?', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(ResearchFollowUpJob::class, fn (ResearchFollowUpJob $job) => $job->task->parent_task_id === $task->id);
});

it('records the Slack user who replied on the follow-up task', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->success()->create([
        'source' => 'slack',
        'slack_channel' => 'C123',
        'slack_thread_ts' => '111.222',
        'slack_user_id' => 'U_REQUESTER',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'branch_name' => 'yak/x',
    ]);

    $body = slackThreadReplyPayload('Please also add a test', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();

    $child = YakTask::where('parent_task_id', $task->id)->firstOrFail();
    expect($child->slack_user_id)->toBe('U_REQUESTER')
        ->and($child->slack_follow_up_user_id)->toBe('U_REPLY_USER');
});

it('a Slack thread reply on a task held for a co-owner starts a follow-up and supersedes the request', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $held = YakTask::factory()->awaitingCoOwner()->create(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);
    $request = CoOwnerRequest::factory()->create(['task_id' => $held->id]);

    $body = slackThreadReplyPayload('Please also add a test', 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    expect($request->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded)
        ->and($held->fresh()->status)->toBe(TaskStatus::Success)
        ->and(YakTask::where('parent_task_id', $held->id)->first()->source)->toBe('slack');
    Queue::assertPushed(RunFollowUpJob::class);
});

/*
|--------------------------------------------------------------------------
| Thread reply on a stopped task without a PR
|--------------------------------------------------------------------------
*/

function postStoppedThreadReply(string $text = 'try the other approach'): TestResponse
{
    $body = slackThreadReplyPayload($text, 'C123', '111.222');
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    return test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

it('retries a failed task and answers in the thread when someone replies', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    YakTask::factory()->failed()->create([
        'source' => 'slack', 'repo' => $repository->slug, 'pr_url' => null,
        'slack_channel' => 'C123', 'slack_thread_ts' => '111.222',
    ]);

    postStoppedThreadReply()->assertSuccessful()->assertWebhookJson(['handled' => 'stopped_task_reply']);

    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->message === 'Trying again with your note.' && $job->personalize === false);
});

it('a reply to a stopped task goes into its retry and other waiting requests stay queued', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    $task = YakTask::factory()->failed()->create([
        'source' => 'slack', 'repo' => $repository->slug, 'pr_url' => null, 'description' => 'Rename the button',
        'slack_channel' => 'C123', 'slack_thread_ts' => '111.222',
    ]);
    $waiting = PendingSteeringMessage::queueFor($task, 'Also update the footer', 'slack', authorName: 'Sam Example');
    $yakNote = PendingSteeringMessage::queueFor($task, 'CI failed on an earlier push', 'ci');

    postStoppedThreadReply('try the other approach')->assertSuccessful()->assertWebhookJson(['handled' => 'stopped_task_reply']);

    expect($task->fresh()->description)->toContain('try the other approach')->toContain('CI failed on an earlier push')->not->toContain('Also update the footer')
        ->and(PendingSteeringMessage::query()->whereKey($waiting->id)->exists())->toBeTrue()
        ->and(PendingSteeringMessage::query()->whereKey($yakNote->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('tells the starter a cancelled task stays stopped', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    YakTask::factory()->create([
        'source' => 'slack', 'status' => TaskStatus::Cancelled, 'pr_url' => null,
        'slack_channel' => 'C123', 'slack_thread_ts' => '111.222',
    ]);

    postStoppedThreadReply()->assertSuccessful()->assertWebhookJson(['handled' => 'stopped_task_reply']);

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->message === 'This was stopped. Start a new request to try again.');
});

function postSlackBody(string $body): TestResponse
{
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    return test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

it('retries a stopped task once when a reply that mentions Yak arrives as both events', function (array $order) {
    Queue::fake()->except(ProcessWebhookJob::class);
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    YakTask::factory()->failed()->create([
        'source' => 'slack', 'repo' => $repository->slug, 'pr_url' => null,
        'slack_channel' => 'C123', 'slack_thread_ts' => '111.222',
    ]);
    $text = '<@U_BOT_ID> try the other approach';
    $events = [
        'message' => fn () => postSlackBody(slackThreadReplyPayload($text, 'C123', '111.222')),
        'mention' => fn () => postSlackBody(slackThreadReplyPayload($text, 'C123', '111.222', ['event' => ['type' => 'app_mention']])),
    ];

    foreach ($order as $name) {
        $events[$name]()->assertSuccessful();
    }

    expect(YakTask::count())->toBe(1);
    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, 1);
})->with([
    'message first' => [['message', 'mention']],
    'mention first' => [['mention', 'message']],
]);
