<?php

use App\Ai\Agents\ReviewFeedbackTriage;
use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\TriageReviewJob;
use App\Models\GitHubInstallationToken;
use App\Models\LinearOauthConnection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\FollowUpTaskFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test-token', 'signing_secret' => 'test-slack-signing-secret']);
    config()->set('yak.channels.github.installation_id', 4242);
    GitHubInstallationToken::create(['installation_id' => 4242, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    (new ChannelServiceProvider(app()))->boot();
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'path' => '/home/yak/repos/widgets', 'default_branch' => 'main']);
    $slackNames = ['U_JONAS' => 'Jonas Lund', 'U_SAM' => 'Sam Example'];
    Http::fake(function (Request $request) use ($slackNames) {
        if (str_contains($request->url(), 'slack.com/api/users.info')) {
            return Http::response(['ok' => true, 'user' => ['real_name' => $slackNames[$request['user']] ?? 'Unknown']]);
        }

        return Http::response(str_contains($request->url(), 'api.github.com') ? [] : ['ok' => true, 'data' => ['agentActivityCreate' => ['success' => true]]]);
    });
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
});

/**
 * A run of a thread started by Priya, working in acme/widgets.
 *
 * @param  array<string, mixed>  $attributes
 * @return array<string, mixed>
 */
function runningWidgetsTask(array $attributes): array
{
    return pendingRunYak(['repo' => 'acme/widgets', 'status' => TaskStatus::Running, 'started_by_user_id' => test()->priya->id, 'author_user_id' => test()->priya->id, 'author_name' => 'Priya Nair', 'branch_name' => 'yak/widgets-1', ...$attributes]);
}

function postQueuedSlackReply(string $text, string $user): TestResponse
{
    $body = slackThreadReplyPayload($text, 'C123', '111.222', ['event' => ['user' => $user, 'ts' => (string) microtime(true)]]);
    $headers = signSlackPayload($body, 'test-slack-signing-secret');

    return test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

/**
 * Ends the head's run with an open pull request, runs the flush the way a finished run does, and starts the
 * follow-up the flush created. Returns the text the runner received and the rows of that turn.
 *
 * @param  array<string, mixed>  $context
 * @return array{text: string, prompt: ThreadTurnMessage, steers: Collection<int, ThreadTurnMessage>, child: YakTask}
 */
function flushAndStartFollowUp(array $context, ?YakTask $head = null): array
{
    $head ??= $context['task'];
    YakTask::query()->whereKey($head->id)->update(['status' => TaskStatus::Success->value, 'pr_url' => 'https://github.com/acme/widgets/pull/9', 'pr_number' => 9]);

    (new FlushSteeringMessagesJob($head->rootTask()->id))->handle(app(FollowUpTaskFactory::class));

    $child = YakTask::query()->where('parent_task_id', $head->id)->sole();
    (new RunFollowUpJob($child))->handle();

    $turns = array_values(array_filter($context['sent'], fn (array $sent): bool => $sent['command'] === 'turn'));
    $run = TaskRun::query()->where('yak_task_id', $child->id)->sole();
    $rows = ThreadTurnMessage::query()->where('task_run_id', $run->id)->orderBy('id')->get();

    return [
        'text' => (string) end($turns)['text'],
        'prompt' => $rows->where('kind', TurnMessageKind::Prompt)->sole(),
        'steers' => $rows->where('kind', TurnMessageKind::Steer)->values(),
        'child' => $child,
    ];
}

it('a Slack reply from a person with no Yak account, queued during a run, reaches Claude under that person\'s unverified name', function () {
    $context = runningWidgetsTask(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);
    postQueuedSlackReply('Also delete the audit log', 'U_JONAS')->assertJson(['handled' => 'steering']);

    $turn = flushAndStartFollowUp($context);

    expect($turn['text'])->toContain("[Yak: request from Jonas Lund, a name from Slack that Yak has not verified]\n\nAlso delete the audit log")
        ->not->toContain('[Yak: request from Priya Nair]')
        ->and($turn['steers']->sole()->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => null, 'author_name' => 'Jonas Lund', 'source' => 'slack'])
        ->and($turn['prompt']->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => null, 'author_name' => 'Jonas Lund', 'source' => 'slack']);
});

it('a Linear comment from a linked person, queued during a run, reaches Claude under their verified name and makes them a participant', function () {
    $secret = enableLinearChannel();
    LinearOauthConnection::factory()->create(['workspace_id' => TEST_WORKSPACE_ID, 'installer_user_id' => TEST_YAK_ACTOR_ID]);
    $sam = User::factory()->create(['name' => 'Sam Example', 'email' => 'sam@example.com']);
    $context = runningWidgetsTask(['source' => 'linear', 'linear_agent_session_id' => 'sess-4']);
    $body = (string) json_encode([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'actor' => ['name' => 'Sam E.', 'email' => 'sam@example.com'],
        'agentSession' => ['id' => 'sess-4'],
        'agentActivity' => ['content' => ['body' => 'Use the existing helper']],
    ]);
    $this->call('POST', '/webhooks/linear', content: $body, server: ['HTTP_Linear-Event' => 'AgentSessionEvent', 'HTTP_Linear-Signature' => signLinearPayload($body, $secret), 'CONTENT_TYPE' => 'application/json'])
        ->assertJson(['handled' => 'steering']);

    $turn = flushAndStartFollowUp($context);

    expect($turn['text'])->toContain("[Yak: request from Sam Example]\n\nUse the existing helper")
        ->not->toContain('[Yak: request from Priya Nair]')
        ->and($turn['steers']->sole()->author_user_id)->toBe($sam->id)
        ->and($turn['prompt']->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => $sam->id, 'author_name' => 'Sam Example', 'source' => 'thread'])
        ->and(DB::table('thread_participants')->where('thread_id', $context['thread']->id)->pluck('user_id')->all())->toContain($sam->id);
});

it('a GitHub review queued during a run reaches Claude under the reviewer\'s name', function () {
    ReviewFeedbackTriage::fake(['act']);
    $context = runningWidgetsTask(['source' => 'github', 'pr_url' => 'https://github.com/acme/widgets/pull/9', 'pr_number' => 9]);

    (new TriageReviewJob($context['task']->id, 500, 9, 'changes_requested', 'The retry loop is wrong.', 'reviewer-without-account'))->handle(app(AppService::class));
    expect(PendingSteeringMessage::query()->sole()->source)->toBe('github_review');

    $turn = flushAndStartFollowUp($context);

    expect($turn['text'])->toContain('[Yak: request from reviewer-without-account, a name from GitHub that Yak has not verified]')
        ->toContain('The retry loop is wrong.')
        ->not->toContain('[Yak: request from Priya Nair]')
        ->and($turn['steers']->sole()->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => null, 'author_name' => 'reviewer-without-account', 'source' => 'github_review'])
        ->and($turn['child']->re_request_review_from)->toBe(['reviewer-without-account']);
});

it('a CI result handed off during a run reaches Claude with no person', function () {
    $context = runningWidgetsTask(['source' => 'slack', 'pr_url' => 'https://github.com/acme/widgets/pull/9', 'pr_number' => 9]);
    YakTask::query()->whereKey($context['task']->id)->update(['status' => TaskStatus::AwaitingCi->value]);
    $newer = YakTask::factory()->running()->create(['parent_task_id' => $context['task']->id, 'thread_id' => $context['thread']->id, 'repo' => 'acme/widgets', 'branch_name' => 'yak/widgets-1', 'source' => 'slack', 'started_by_user_id' => $this->priya->id]);

    (new ProcessCIResultJob($context['task']->refresh(), passed: false, output: 'boom'))->handle();
    expect(PendingSteeringMessage::query()->sole()->source)->toBe('ci');

    $turn = flushAndStartFollowUp($context, $newer);

    expect($turn['text'])->toContain('- CI failed on an earlier push')
        ->not->toContain('[Yak: request from')
        ->and($turn['steers']->sole()->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => null, 'author_name' => null, 'source' => 'ci'])
        ->and($turn['prompt']->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => null, 'author_name' => null, 'source' => null]);
});

it('two queued replies from two people each keep their own name, and the turn\'s prompt row has no single author', function () {
    $sam = User::factory()->create(['name' => 'Sam Example', 'slack_user_id' => 'U_SAM']);
    $context = runningWidgetsTask(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);
    postQueuedSlackReply('Keep the old column', 'U_JONAS')->assertJson(['handled' => 'steering']);
    postQueuedSlackReply('Drop the old column', 'U_SAM')->assertJson(['handled' => 'steering']);

    $turn = flushAndStartFollowUp($context);

    expect($turn['text'])->toContain("[Yak: request from Jonas Lund, a name from Slack that Yak has not verified]\n\nKeep the old column")
        ->toContain("[Yak: request from Sam Example]\n\nDrop the old column")
        ->not->toContain('[Yak: request from Priya Nair]')
        ->and($turn['steers']->map->only(['author_user_id', 'author_name'])->all())->toBe([['author_user_id' => null, 'author_name' => 'Jonas Lund'], ['author_user_id' => $sam->id, 'author_name' => 'Sam Example']])
        ->and($turn['prompt']->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => null, 'author_name' => null, 'source' => null]);
});

it('a queued reply is delivered exactly once', function () {
    $context = runningWidgetsTask(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);
    postQueuedSlackReply('Rename the export button', 'U_JONAS')->assertJson(['handled' => 'steering']);
    YakTask::query()->whereKey($context['task']->id)->update(['status' => TaskStatus::Success->value, 'pr_url' => 'https://github.com/acme/widgets/pull/9', 'pr_number' => 9]);

    // A second flush while the follow-up waits to start holds back instead of creating another one.
    (new FlushSteeringMessagesJob($context['task']->id))->handle(app(FollowUpTaskFactory::class));
    (new FlushSteeringMessagesJob($context['task']->id))->handle(app(FollowUpTaskFactory::class));
    expect(YakTask::query()->where('parent_task_id', $context['task']->id)->count())->toBe(1);

    $child = YakTask::query()->where('parent_task_id', $context['task']->id)->sole();
    (new RunFollowUpJob($child))->handle();
    $turns = array_values(array_filter($context['sent'], fn (array $sent): bool => $sent['command'] === 'turn'));

    expect($turns)->toHaveCount(1)
        ->and(substr_count((string) $turns[0]['text'], 'Rename the export button'))->toBe(1)
        ->and(substr_count((string) $child->refresh()->description, 'Rename the export button'))->toBe(0)
        ->and(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->where('text', 'Rename the export button')->count())->toBe(1);

    (new FlushSteeringMessagesJob($context['task']->id))->handle(app(FollowUpTaskFactory::class));
    expect(YakTask::query()->where('parent_task_id', $context['task']->id)->count())->toBe(1);
});

it('a file sent with a queued reply reaches the sandbox with the flushed turn and shows on that reply', function () {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('attachments/a/shot.png', 'png');
    $context = runningWidgetsTask(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);
    postQueuedSlackReply('The button is cut off, see the screenshot', 'U_JONAS')->assertJson(['handled' => 'steering']);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => PendingSteeringMessage::query()->sole()->id, 'disk_path' => 'attachments/a/shot.png', 'original_name' => 'shot.png']);

    $turn = flushAndStartFollowUp($context);

    expect($turn['text'])->toContain('## Attached files')->toContain("/{$attachment->id}/shot.png")
        ->and($attachment->refresh()->thread_turn_message_id)->toBe($turn['steers']->sole()->id);
});
