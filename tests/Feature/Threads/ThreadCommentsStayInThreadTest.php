<?php

use App\Channels\ChannelRegistry;
use App\Enums\NotificationType;
use App\Enums\ThreadSandboxState;
use App\Jobs\SendNotificationJob;
use App\Models\LinearOauthConnection;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\Push\PushRecipients;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

const SECRET_COMMENT = 'Secret plan: rename the Won column';

/**
 * Priya starts a turn through the real start path, Jonas commented first, and Claude read the comment.
 *
 * @return array{0: Thread, 1: YakTask, 2: User, 3: User, 4: TaskRun}
 */
function threadWithDeliveredComment(string $source = 'dashboard'): array
{
    [$thread, $task] = threadWithTask();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn', 'interrupt')->byDefault();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread->forceFill(['title' => 'Rename the helper', 'sandbox_state' => ThreadSandboxState::Running])->save();
    $task->forceFill([
        'source' => $source,
        'description' => 'Rename the helper',
        'result_summary' => 'Renamed the helper.',
        'started_by_user_id' => $priya->id,
        'responsible_user_id' => $priya->id,
    ])->save();
    app(ThreadParticipants::class)->record($thread, $priya);

    test()->actingAs($jonas)->postJson(route('threads.comments.store', $thread), ['body' => SECRET_COMMENT])->assertOk();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', $priya, null);
    expect($run->prompt)->toContain(SECRET_COMMENT);

    return [$thread->refresh(), $task->refresh(), $priya, $jonas, $run];
}

/**
 * @return list<Request>
 */
function recordedRequestsTo(string $needle): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_contains($request->url(), $needle))
        ->values()
        ->all();
}

it('keeps comments out of the pull request description', function () {
    [, $task] = threadWithDeliveredComment();

    $body = app(PullRequestBodyBuilder::class)->build($task);

    expect($body)->not->toContain('Secret plan')->not->toContain('[Yak:')->not->toContain('Requested by')->not->toContain('Jonas');
});

it('keeps comments out of the Slack reply', function () {
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'secret']);
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '2.2'])]);
    [, $task] = threadWithDeliveredComment('slack');
    $task->forceFill(['slack_channel' => 'C1', 'slack_thread_ts' => '1.1', 'pr_url' => 'https://github.com/acme/widgets/pull/9'])->save();

    (new SendNotificationJob($task, NotificationType::Result, 'PR created: https://github.com/acme/widgets/pull/9', personalize: false))
        ->handle(app(ChannelRegistry::class));

    $posts = recordedRequestsTo('chat.postMessage');
    expect($posts)->not->toBeEmpty();
    foreach ($posts as $post) {
        expect(json_encode($post->data()))->not->toContain('Secret plan')->not->toContain('[Yak:');
    }
});

it('keeps comments out of the Linear reply', function () {
    config()->set('yak.channels.linear.webhook_secret', 'test-secret');
    Http::fake(['*' => Http::response(['data' => ['success' => true]])]);
    LinearOauthConnection::factory()->create();
    [, $task] = threadWithDeliveredComment('linear');
    $task->forceFill(['external_id' => 'issue-uuid', 'linear_agent_session_id' => 'session-1'])->save();
    ThreadLinearIssue::factory()->create(['thread_id' => $task->thread_id, 'linear_issue_id' => 'issue-uuid', 'agent_session_id' => 'session-1', 'origin' => 'started_thread']);

    (new SendNotificationJob($task, NotificationType::Result, 'PR created: https://github.com/acme/widgets/pull/9', personalize: false))
        ->handle(app(ChannelRegistry::class));

    $posts = recordedRequestsTo('api.linear.app');
    expect($posts)->not->toBeEmpty();
    foreach ($posts as $post) {
        expect(json_encode($post->data()))->not->toContain('Secret plan')->not->toContain('[Yak:');
    }
});

it('keeps comments out of the thread list and the title', function () {
    [$thread, , $priya] = threadWithDeliveredComment();

    expect(json_encode(ThreadList::rowFor($priya, $thread)))->not->toContain('Secret plan')
        ->and($thread->fresh()->title)->not->toContain('Secret plan')
        ->and(ThreadList::for($priya, search: 'Secret plan')['threads'])->toBe([]);
});

it('does not count a commenter as a requester', function () {
    [$thread, , $priya, $jonas, $run] = threadWithDeliveredComment();

    expect(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('name')->all())->toBe(['Priya Nair'])
        ->and(app(ThreadRequesters::class)->since($thread)->pluck('name')->all())->toBe(['Priya Nair'])
        ->and(collect(app(PushRecipients::class)->forTurn($run))->pluck('id')->all())->toBe([$priya->id])
        ->and($jonas->id)->not->toBe($priya->id);
});
