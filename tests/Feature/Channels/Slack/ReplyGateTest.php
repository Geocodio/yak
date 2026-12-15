<?php

use App\Ai\Agents\SlackReplyCheck;
use App\Ai\Agents\TaskIntentClassifier;
use App\Channels\Slack\SenderPolicy;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\Threads\ThreadQueue;
use App\Services\Threads\ThreadTurns;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    config()->set('yak.channels.slack', [
        'driver' => 'slack',
        'bot_token' => 'xoxb-test-token',
        'signing_secret' => 'test-slack-signing-secret',
    ]);
    (new ChannelServiceProvider(app()))->boot();
    Http::fake([
        'slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['profile' => ['display_name' => 'Sam Example']]]),
        '*' => Http::response(['ok' => true]),
    ]);
    Queue::fake()->except(ProcessWebhookJob::class);
});

/**
 * A Yak thread whose task lives in the Slack thread C123 / 111.222.
 *
 * @param  array<string, mixed>  $attributes
 */
function slackThreadWork(array $attributes = []): YakTask
{
    [$thread] = threadWithTask();

    return YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222', 'repo' => 'acme/web', 'pr_url' => null, ...$attributes]);
}

function postGatePayload(string $text, array $event = [], ?string $channel = null): TestResponse
{
    $body = slackThreadReplyPayload($text, $channel ?? 'C123', '111.222', ['event' => $event]);
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    return test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

function postGateMention(string $text, array $event = []): TestResponse
{
    return postGatePayload('<@U_BOT_ID> ' . $text, ['type' => 'app_mention', 'ts' => '2000.000001', ...$event]);
}

function slackTaskCount(): int
{
    return YakTask::where('slack_thread_ts', '111.222')->count();
}

function slackPostCount(string $method): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $method))->count();
}

function enableIntentClassifier(string $mode): void
{
    config()->set('yak.intent_classifier.enabled', true);
    TaskIntentClassifier::fake([$mode]);
}

it('keeps a colleague remark as one comment and starts nothing', function () {
    fakeSlackReplyCheck('silent');
    $task = slackThreadWork(['mode' => TaskMode::Research, 'status' => TaskStatus::Success]);

    postGatePayload('I think the cache is stale, Jonas', ['event_id' => 'Ev1'])->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);
    postGatePayload('I think the cache is stale, Jonas', ['ts' => '1234567899.999999'])->assertSuccessful();

    $comment = ThreadComment::query()->sole();
    expect($comment->thread_id)->toBe($task->thread_id)
        ->and($comment->author_user_id)->toBeNull()
        ->and($comment->author_name)->toBe('Sam Example')
        ->and($comment->body)->toBe('I think the cache is stale, Jonas')
        ->and(slackTaskCount())->toBe(1);
    Queue::assertNothingPushed();
    expect(slackPostCount('chat.postMessage'))->toBe(0)->and(slackPostCount('reactions.add'))->toBe(0);
});

it('hands a stored remark to the next turn as a comment', function () {
    fakeSlackReplyCheck('silent');
    $task = slackThreadWork();
    postGatePayload('Heads up, the staging data is old')->assertSuccessful();

    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'interrupt')->byDefault();
    $fakes['commands']->shouldReceive('turn')->byDefault();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', null, null);

    expect($run->prompt)->toContain("[Yak: comment from Sam Example, a name that Yak has not verified]\n\nHeads up, the staging data is old")->toContain('Rename the helper');
});

it('keeps a remark from a person with a Yak account as that person', function () {
    fakeSlackReplyCheck('silent');
    $user = User::factory()->create(['name' => 'Priya Nair', 'slack_user_id' => 'U_REPLY_USER']);
    slackThreadWork();

    postGatePayload('Looks fine to me')->assertSuccessful();

    expect(ThreadComment::query()->sole()->author_user_id)->toBe($user->id);
});

it('starts nothing and stores nothing in a thread without Yak work', function () {
    fakeSlackReplyCheck('respond');

    postGatePayload('Anyone seen this before?')->assertSuccessful();

    expect(ThreadComment::count())->toBe(0);
    SlackReplyCheck::assertNeverPrompted();
});

it('follows up when the check says the reply is for Yak', function () {
    fakeSlackReplyCheck('respond');
    $task = slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x']);

    postGatePayload('Please also add a test')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $job): bool => $job->task->parent_task_id === $task->id);
    expect(ThreadComment::count())->toBe(0);
});

it('treats a failed check as a remark', function () {
    SlackReplyCheck::fake(fn () => throw new RuntimeException('API down'));
    slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9']);

    postGatePayload('Please also add a test')->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);

    Queue::assertNothingPushed();
    expect(ThreadComment::count())->toBe(1);
});

it('answers a remark in an open-PR thread the same way', function () {
    fakeSlackReplyCheck('silent');
    slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9']);

    postGatePayload('Jonas, can you review this?')->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
    expect(ThreadComment::count())->toBe(1);
});

it('handles a mention once when it arrives as a mention event and a message event', function (array $order) {
    fakeSlackReplyCheck('respond');
    enableIntentClassifier('research');
    slackThreadWork(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 'sess_x']);
    $events = [
        'message' => fn () => postGatePayload('<@U_BOT_ID> what about a circuit breaker?'),
        'mention' => fn () => postGateMention('what about a circuit breaker?'),
    ];

    foreach ($order as $name) {
        $events[$name]()->assertSuccessful();
    }

    expect(slackTaskCount())->toBe(2)->and(YakTask::where('repo', 'unknown')->count())->toBe(0);
    Queue::assertPushed(ResearchFollowUpJob::class, 1);
    Queue::assertNotPushed(SendNotificationJob::class);
})->with([
    'message first' => [['message', 'mention']],
    'mention first' => [['mention', 'message']],
]);

it('continues finished research from a mention', function () {
    fakeSlackReplyCheck('respond');
    enableIntentClassifier('research');
    $task = slackThreadWork(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 'sess_x']);

    postGateMention('what about a circuit breaker?')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(ResearchFollowUpJob::class, fn (ResearchFollowUpJob $job): bool => $job->task->parent_task_id === $task->id);
});

it('starts a new fix task when a mention asks for a code change on finished research', function () {
    fakeSlackReplyCheck('respond');
    enableIntentClassifier('fix');
    Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    slackThreadWork(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 'sess_x']);

    postGateMention('add the circuit breaker to the client')->assertSuccessful();

    Queue::assertNotPushed(ResearchFollowUpJob::class);
    expect(slackTaskCount())->toBe(2)->and(YakTask::where('slack_thread_ts', '111.222')->latest('id')->first()->mode)->toBe(TaskMode::Fix);
});

it('starts a new task when a mention names another repository', function () {
    fakeSlackReplyCheck('respond');
    Repository::factory()->create(['slug' => 'other-repo', 'is_active' => true]);
    slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9']);

    postGateMention('in other-repo: fix the footer')->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
    expect(slackTaskCount())->toBe(2)->and(YakTask::where('slack_thread_ts', '111.222')->latest('id')->first()->repo)->toBe('other-repo');
});

it('continues an open pull request from a mention', function () {
    fakeSlackReplyCheck('silent');
    $task = slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x']);

    postGateMention('also add a test')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $job): bool => $job->task->parent_task_id === $task->id);
});

it('starts a new task from a mention when only a closed pull request is left', function () {
    fakeSlackReplyCheck('silent');
    Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_merged_at' => now()]);

    postGateMention('fix the footer')->assertSuccessful();

    expect(slackTaskCount())->toBe(2);
});

it('still acts on a mention when the check fails', function () {
    SlackReplyCheck::fake(fn () => throw new RuntimeException('API down'));
    slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x']);

    postGateMention('also add a test')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class);
});

it('treats a direct message reply as addressed without a mention', function () {
    fakeSlackReplyCheck('silent');
    slackThreadWork(['slack_channel' => 'D123', 'status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x']);

    postGatePayload('also add a test', ['channel_type' => 'im'], 'D123')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class);
});

it('takes the answer to an open question from the person asked without a model call', function () {
    SlackReplyCheck::fake()->preventStrayPrompts();
    $task = slackThreadWork(['status' => TaskStatus::AwaitingClarification, 'repo' => 'unknown', 'slack_user_id' => 'U_REPLY_USER', 'clarification_options' => ['acme/web', 'acme/api']]);
    Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);

    postGatePayload('acme/web')->assertSuccessful()->assertWebhookJson(['handled' => 'clarification_reply']);

    expect($task->fresh()->repo)->toBe('acme/web');
    SlackReplyCheck::assertNeverPrompted();
});

it('does not take a colleague remark during a question as the answer', function () {
    fakeSlackReplyCheck('silent');
    $task = slackThreadWork(['status' => TaskStatus::AwaitingClarification, 'repo' => 'unknown', 'slack_user_id' => 'U_ASKER', 'clarification_options' => ['acme/web', 'acme/api']]);

    postGatePayload('I would pick the first one')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification)->and(ThreadComment::count())->toBe(1);
});

it('stops all work, clears the queue, reacts once and posts no text', function (string $text) {
    SlackReplyCheck::fake()->preventStrayPrompts();
    $task = slackThreadWork(['status' => TaskStatus::Running]);
    $finished = slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9']);
    $waiting = PendingSteeringMessage::queueFor($task, 'Also update the footer', 'slack', authorName: 'Sam Example');

    postGateMention($text, ['ts' => '3000.000001'])->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($finished->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PendingSteeringMessage::query()->whereKey($waiting->id)->exists())->toBeFalse();
    Queue::assertNothingPushed();
    expect(slackPostCount('chat.postMessage'))->toBe(0);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'reactions.add') && $request['name'] === 'white_check_mark' && $request['timestamp'] === '3000.000001');
    expect(slackPostCount('reactions.add'))->toBe(1);
    SlackReplyCheck::assertNeverPrompted();
})->with(['stop', 'Please stop!', 'cancel']);

it('ends the running turn without pausing the queue', function () {
    fakeSlackReplyCheck('stop');
    $task = slackThreadWork(['status' => TaskStatus::Running]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn')->byDefault();
    $fakes['commands']->shouldReceive('interrupt')->atLeast()->once();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', null, null);

    postGatePayload('please stop, this is wrong', ['type' => 'app_mention'])->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and(app(ThreadQueue::class)->isPaused(Thread::query()->findOrFail($task->thread_id)))->toBeFalse();
});

it('honours a stop verdict on a reply that mentions nobody', function () {
    fakeSlackReplyCheck('stop');
    $task = slackThreadWork(['status' => TaskStatus::Running]);

    postGatePayload('Yak, leave this one to us')->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('honours a plain stop from the person who was asked a question', function () {
    SlackReplyCheck::fake()->preventStrayPrompts();
    $task = slackThreadWork(['status' => TaskStatus::AwaitingClarification, 'repo' => 'unknown', 'slack_user_id' => 'U_REPLY_USER']);

    postGatePayload('stop')->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('mutes the thread after a stop until a mention is acted on', function () {
    SlackReplyCheck::fake(['verdict' => 'respond', 'reason' => 'test'])->preventStrayPrompts();
    Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    slackThreadWork(['status' => TaskStatus::Running]);

    postGateMention('stop')->assertWebhookJson(['handled' => 'stop']);
    postGatePayload('I will look at it tomorrow', ['ts' => '4000.000001'])->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);

    expect(ThreadComment::count())->toBe(1)->and(Cache::has('slack-thread-muted:C123:111.222'))->toBeTrue();
    SlackReplyCheck::assertNeverPrompted();

    postGateMention('fix the footer')->assertSuccessful();

    expect(Cache::has('slack-thread-muted:C123:111.222'))->toBeFalse()->and(slackTaskCount())->toBe(2);
    Queue::assertPushed(RunYakJob::class);
});

it('lets the check decide on a bare stop between colleagues', function () {
    fakeSlackReplyCheck('silent');
    $task = slackThreadWork(['status' => TaskStatus::Running]);

    postGatePayload('stop')->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);

    expect($task->fresh()->status)->toBe(TaskStatus::Running);
});

it('does not read ordinary words before a colon as another repository', function () {
    fakeSlackReplyCheck('respond');
    Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    slackThreadWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9']);

    postGateMention('in short: make the footer smaller')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class);
});

it('finds its own Slack user id when only the workspace id is cached', function () {
    Cache::forever('slack-workspace-team-id', 'T_ACME');
    app()->forgetInstance(SenderPolicy::class);
    Http::swap(new Factory);
    Http::fake(['slack.com/api/auth.test*' => Http::response(['ok' => true, 'team_id' => 'T_ACME', 'user_id' => 'U_YAK'])]);

    expect(app(SenderPolicy::class)->botUserId())->toBe('U_YAK')
        ->and(Cache::get('slack-bot-user-id'))->toBe('U_YAK');
});
