<?php

use App\Ai\Agents\SlackReplyCheck;
use App\Ai\Agents\TaskIntentClassifier;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\User;
use App\Services\Threads\ThreadQueue;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    slackIntakeBoot();
    slackIntakeHttp(['slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['profile' => ['display_name' => 'Sam Example']]])]);
});

const SLACK_GATE_PR = ['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x'];

it('keeps a remark between colleagues as one comment and starts nothing', function () {
    fakeSlackReplyCheck('silent');
    $task = slackIntakeThreadTask(SLACK_GATE_PR);

    slackIntakeReply('I think the cache is stale, Jonas')->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);
    slackIntakeReply('I think the cache is stale, Jonas')->assertSuccessful();

    expect(ThreadComment::query()->sole())
        ->thread_id->toBe($task->thread_id)
        ->author_user_id->toBeNull()
        ->author_name->toBe('Sam Example')
        ->body->toBe('I think the cache is stale, Jonas')
        ->and(slackIntakeTasks()->count())->toBe(1)
        ->and(slackIntakeSent('chat.postMessage'))->toBe([])
        ->and(slackIntakeSent('reactions.add'))->toBe([]);
    Queue::assertNothingPushed();
});

it('keeps the remark of a person with a Yak account as theirs and hands it to the next turn', function () {
    fakeSlackReplyCheck('silent');
    $user = User::factory()->create(['name' => 'Priya Nair', 'slack_user_id' => 'U_REPLY_USER']);
    $task = slackIntakeThreadTask();

    slackIntakeReply('Heads up, the staging data is old')->assertSuccessful();

    expect(ThreadComment::query()->sole()->author_user_id)->toBe($user->id);

    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'interrupt', 'turn')->byDefault();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', null, null);

    expect($run->prompt)->toContain('Heads up, the staging data is old')->toContain('comment from Priya Nair')->toContain('Rename the helper');
});

it('neither stores nor checks a reply in a thread without Yak work', function () {
    slackIntakeReply('Anyone seen this before?')->assertSuccessful();

    expect(ThreadComment::count())->toBe(0);
    SlackReplyCheck::assertNeverPrompted();
});

it('follows up when the check says that a reply is for Yak', function () {
    $task = slackIntakeThreadTask(SLACK_GATE_PR);

    slackIntakeReply('Please also add a test')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $job): bool => $job->task->parent_task_id === $task->id);
    expect(ThreadComment::count())->toBe(0);
});

it('takes a failed check as a remark, but still acts on a mention', function () {
    SlackReplyCheck::fake(fn () => throw new RuntimeException('API down'));
    slackIntakeThreadTask(SLACK_GATE_PR);

    slackIntakeReply('Please also add a test')->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);

    Queue::assertNothingPushed();
    expect(ThreadComment::count())->toBe(1);

    slackIntakeMention('also add a test')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class);
});

it('handles a mention once when it arrives as a mention event and a message event', function (array $order) {
    config()->set('yak.intent_classifier.enabled', true);
    TaskIntentClassifier::fake(['research']);
    slackIntakeThreadTask(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 'sess_x']);
    $events = [
        'message' => fn () => slackIntakeReply('<@U_BOT_ID> what about a circuit breaker?'),
        'mention' => fn () => slackIntakeMention('what about a circuit breaker?'),
    ];

    foreach ($order as $name) {
        $events[$name]()->assertSuccessful();
    }

    expect(slackIntakeTasks()->count())->toBe(2)->and(slackIntakeTasks()->where('repo', 'unknown')->count())->toBe(0);
    Queue::assertPushed(ResearchFollowUpJob::class, 1);
    Queue::assertNotPushed(SendNotificationJob::class);
})->with([
    'message first' => [['message', 'mention']],
    'mention first' => [['mention', 'message']],
]);

it('starts a new fix task when a mention asks for a code change on finished research', function () {
    config()->set('yak.intent_classifier.enabled', true);
    TaskIntentClassifier::fake(['fix']);
    Repository::factory()->create(['slug' => 'acme/web']);
    slackIntakeThreadTask(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 'sess_x']);

    slackIntakeMention('add the circuit breaker to the client')->assertSuccessful();

    Queue::assertNotPushed(ResearchFollowUpJob::class);
    expect(slackIntakeTasks()->count())->toBe(2)->and(slackIntakeTasks()->latest('id')->first()->mode)->toBe(TaskMode::Fix);
});

it('continues an open pull request from a mention unless it names another repository', function (string $text, string $repository, bool $isNew) {
    fakeSlackReplyCheck('silent');
    Repository::factory()->create(['slug' => 'other-repo']);
    Repository::factory()->create(['slug' => 'acme/web']);
    $task = slackIntakeThreadTask(SLACK_GATE_PR);

    slackIntakeMention($text)->assertSuccessful();

    $next = slackIntakeTasks()->latest('id')->first();
    expect($next->repo)->toBe($repository)->and($next->parent_task_id)->toBe($isNew ? null : $task->id);
})->with([
    'plain' => ['also add a test', 'acme/web', false],
    'ordinary words before a colon' => ['in short: make the footer smaller', 'acme/web', false],
    'another repository' => ['in other-repo: fix the footer', 'other-repo', true],
]);

it('starts a new task from a mention when only a merged pull request is left', function () {
    Repository::factory()->create(['slug' => 'acme/web']);
    slackIntakeThreadTask([...SLACK_GATE_PR, 'pr_merged_at' => now()]);

    slackIntakeMention('fix the footer')->assertSuccessful();

    expect(slackIntakeTasks()->count())->toBe(2)->and(slackIntakeTasks()->latest('id')->first()->parent_task_id)->toBeNull();
});

it('treats a reply in a direct message as addressed without a mention', function () {
    fakeSlackReplyCheck('silent');
    slackIntakeThreadTask([...SLACK_GATE_PR, 'slack_channel' => 'D123']);

    slackIntakeReply('also add a test', ['channel' => 'D123', 'channel_type' => 'im'])->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(RunFollowUpJob::class);
});

it('takes the answer of the person who was asked without a model call', function () {
    SlackReplyCheck::fake()->preventStrayPrompts();
    Repository::factory()->create(['slug' => 'acme/web']);
    $task = slackIntakeThreadTask(['status' => TaskStatus::AwaitingClarification, 'repo' => 'unknown', 'slack_user_id' => 'U_REPLY_USER', 'clarification_options' => ['acme/web', 'acme/api']]);

    slackIntakeReply('acme/web')->assertSuccessful()->assertWebhookJson(['handled' => 'clarification_reply']);

    expect($task->fresh()->repo)->toBe('acme/web');
});

it('does not take the remark of a colleague for the answer to an open question', function () {
    fakeSlackReplyCheck('silent');
    $task = slackIntakeThreadTask(['status' => TaskStatus::AwaitingClarification, 'repo' => 'unknown', 'slack_user_id' => 'U_ASKER', 'clarification_options' => ['acme/web', 'acme/api']]);

    slackIntakeReply('I would pick the first one')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification)->and(ThreadComment::count())->toBe(1);
});

it('stops all work on a plain stop word, clears the queue, reacts once and posts no text', function (string $text) {
    SlackReplyCheck::fake()->preventStrayPrompts();
    $task = slackIntakeThreadTask(['status' => TaskStatus::Running]);
    $finished = slackIntakeThreadTask(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/9']);
    $waiting = PendingSteeringMessage::queueFor($task, 'Also update the footer', 'slack', authorName: 'Sam Example');

    slackIntakeMention($text, ['ts' => '3000.000001'])->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($finished->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PendingSteeringMessage::query()->whereKey($waiting->id)->exists())->toBeFalse()
        ->and(slackIntakeSent('chat.postMessage'))->toBe([]);
    $reactions = slackIntakeSent('reactions.add');
    expect($reactions)->toHaveCount(1)
        ->and($reactions[0]->data())->toBe(['channel' => 'C123', 'timestamp' => '3000.000001', 'name' => 'white_check_mark']);
    Queue::assertNothingPushed();
})->with(['stop', 'Please stop!', 'cancel']);

it('honours a plain stop from the person who was asked a question', function () {
    SlackReplyCheck::fake()->preventStrayPrompts();
    $task = slackIntakeThreadTask(['status' => TaskStatus::AwaitingClarification, 'repo' => 'unknown', 'slack_user_id' => 'U_REPLY_USER']);

    slackIntakeReply('stop')->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('ends the running turn on a stop verdict without pausing the queue', function () {
    fakeSlackReplyCheck('stop');
    $task = slackIntakeThreadTask(['status' => TaskStatus::Running]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn')->byDefault();
    $fakes['commands']->shouldReceive('interrupt')->atLeast()->once();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', null, null);

    slackIntakeReply('please stop, this is wrong', ['type' => 'app_mention'])->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and(app(ThreadQueue::class)->isPaused(Thread::query()->findOrFail($task->thread_id)))->toBeFalse();
});

it('leaves a bare stop between colleagues to the check, and obeys its stop verdict', function () {
    fakeSlackReplyCheck('silent');
    $task = slackIntakeThreadTask(['status' => TaskStatus::Running]);

    slackIntakeReply('stop')->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);

    expect($task->fresh()->status)->toBe(TaskStatus::Running);

    fakeSlackReplyCheck('stop');
    slackIntakeReply('Yak, leave this one to us', ['ts' => '4000.000001'])->assertSuccessful()->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('mutes the thread after a stop until a mention is acted on', function () {
    SlackReplyCheck::fake(['verdict' => 'respond', 'reason' => 'test'])->preventStrayPrompts();
    Repository::factory()->create(['slug' => 'acme/web']);
    slackIntakeThreadTask(['status' => TaskStatus::Running]);

    slackIntakeMention('stop')->assertWebhookJson(['handled' => 'stop']);
    slackIntakeReply('I will look at it tomorrow', ['ts' => '4000.000001'])->assertSuccessful()->assertWebhookJson(['skipped' => 'not_for_yak']);

    expect(ThreadComment::count())->toBe(1);
    SlackReplyCheck::assertNeverPrompted();

    slackIntakeMention('fix the footer', ['ts' => '5000.000001'])->assertSuccessful();

    expect(slackIntakeTasks()->count())->toBe(2);
    Queue::assertPushed(RunYakJob::class);

    fakeSlackReplyCheck('respond');
    slackIntakeReply('and the header', ['ts' => '6000.000001'])->assertSuccessful()->assertWebhookJson(['handled' => 'steering']);
});
