<?php

use App\Enums\SteeringMode;
use App\Enums\TaskRunKind;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Http\Resources\ThreadMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\SteeringText;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/QueueRewriteHelpers.php';

/**
 * An idle thread with its head task, ready for a next turn.
 *
 * @return array{0: Thread, 1: YakTask}
 */
function queueRewriteReady(): array
{
    queueRewriteFakes();
    [$thread, $run, $task] = queueRewriteThread();
    queueRewriteEnd($run);

    return [$thread, $task];
}

/**
 * The conversation as the page shows it, without the message that opened the task.
 *
 * @return list<array<string, mixed>>
 */
function queueRewriteConversation(Thread $thread): array
{
    return array_values(array_filter(ThreadMessagesData::for($thread), fn (array $message): bool => $message['id'] !== 'initial-message'));
}

it('counts queued messages of people and channels as requests, not Yak\'s own notes or steers', function () {
    [$thread, , $task] = queueRewriteThread();
    $person = queueRewriteMessage($task, 'Rename the helper');
    $slack = queueRewriteMessage($task, 'Fix the label too', source: 'slack');
    $system = queueRewriteMessage($task, 'A note from Yak', source: 'system');
    $ci = queueRewriteMessage($task, 'CI is red', source: 'ci');
    queueRewriteMessage($task, 'Steered at the agent', mode: SteeringMode::Steer);

    expect(queueRewriteWaiting($thread))->toBe([$person->id, $slack->id])
        ->and(PendingSteeringMessage::nextRequestFor($thread)->id)->toBe($person->id)
        ->and(PendingSteeringMessage::yakNotesFor($task)->pluck('id')->all())->toBe([$system->id, $ci->id]);

    $task->forceFill(['answer_only' => true])->save();

    expect(PendingSteeringMessage::yakNotesFor($task)->all())->toBe([]);
});

it('orders requests by the given position, then by arrival', function () {
    [$thread, , $task] = queueRewriteThread();
    [$first, $second, $third, $fourth] = array_map(fn (string $text) => queueRewriteMessage($task, $text), ['one', 'two', 'three', 'four']);

    expect(queueRewriteWaiting($thread))->toBe([$first->id, $second->id, $third->id, $fourth->id]);

    foreach ([1 => $third, 2 => $first, 3 => $second] as $position => $message) {
        $message->forceFill(['position' => $position])->save();
    }

    expect(queueRewriteWaiting($thread))->toBe([$third->id, $first->id, $second->id, $fourth->id]);
});

it('leaves out a request that Claude already read', function () {
    [$thread, $run, $task] = queueRewriteThread();
    $read = queueRewriteMessage($task, 'already read');
    $waiting = queueRewriteMessage($task, 'still waiting');
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Started, 'pending_steering_message_id' => $read->id]);

    expect(queueRewriteWaiting($thread))->toBe([$waiting->id]);
});

it('finds no request on a thread without a task', function () {
    $thread = Thread::factory()->create();

    expect(queueRewriteWaiting($thread))->toBe([])
        ->and(PendingSteeringMessage::nextRequestFor($thread))->toBeNull();
});

it('gives a channel message the same speaker line whether it is steered or drained', function (string $source, ?string $name) {
    [$thread, , $task] = queueRewriteThread();
    $message = PendingSteeringMessage::queueFor($task, 'Please also cover the empty state.', $source, authorName: $name, mode: SteeringMode::Steer);

    $steered = SteeringText::for($thread, $message);

    expect($steered)->toBe(PendingSteeringMessage::renderForTurn(collect([$message]), $thread))
        ->and($steered)->toStartWith('[Yak: steer from');
})->with([
    'slack' => ['slack', 'Jonas Lund'],
    'linear' => ['linear', 'Sam Example'],
    'github' => ['github_review', 'reviewer-without-account'],
]);

it('gives Yak\'s own note no person line', function () {
    [$thread, , $task] = queueRewriteThread();

    expect(PendingSteeringMessage::renderForTurn(collect([queueRewriteMessage($task, 'CI failed.', source: 'ci')]), $thread))->toBe('- CI failed.');
});

it('shows a queued message as its sender\'s own message once its turn starts', function (string $source, bool $isReply) {
    [$thread, $task] = queueRewriteReady();
    $queued = queueRewriteMessage($task, 'Then update the docs', queueRewritePerson('Ada Author'), $source);
    $queued->forceFill(['uuid' => (string) Str::uuid()])->save();
    $file = TaskAttachment::factory()->create(['yak_task_id' => $task->id, 'pending_steering_message_id' => $queued->id]);
    $head = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $task->id, 'description' => 'Follow-up description']);

    app(ThreadTurns::class)->startRequest($head, $queued->id);
    $rows = queueRewriteConversation($thread);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['text'])->toBe('Then update the docs')
        ->and($rows[0]['authorName'])->toBe('Ada Author')
        ->and($rows[0]['isReply'])->toBe($isReply)
        ->and($rows[0]['state'])->toBe('pending')
        ->and($rows[0]['uuid'])->toBe($queued->uuid)
        ->and($rows[0]['attachmentIds'])->toBe([$file->id])
        ->and($queued->fresh())->toBeNull();
})->with(['typed in Yak' => ['thread', false], 'from Linear' => ['linear', true]]);

it('shows the notes a direct message took along as read with it, and the waiting request still pending', function () {
    [$thread, $task] = queueRewriteReady();
    queueRewriteMessage($task, 'Waiting request');
    queueRewriteMessage($task, 'Yak note', source: 'system');
    queueRewriteMessage($task, 'The build is red', source: 'ci');

    $run = app(ThreadTurns::class)->start($task, 'And the new one', null, null, TaskRunKind::FollowUp, shownText: 'And the new one');

    expect(array_column(queueRewriteConversation($thread), 'text'))->toBe(['The build is red', 'And the new one', 'Waiting request'])
        ->and(PendingSteeringMessage::query()->sole()->text)->toBe('Waiting request');

    $driver = app(ThreadDriver::class);
    $move = new ReflectionMethod($driver, 'moveMessage');

    foreach ([TurnMessageState::Queued, TurnMessageState::Started, TurnMessageState::Completed] as $state) {
        $move->invoke($driver, $run, $run->prompt_uuid, $state);
    }

    expect(array_column(queueRewriteConversation($thread), 'state'))->toBe(['read', 'read', 'pending']);
});

it('keeps a folded sender\'s record when their account is deleted', function () {
    $sender = User::factory()->create();
    [, , $task] = queueRewriteThread();
    PendingSteeringMessage::recordDrained(collect([queueRewriteMessage($task, 'Also rename it', $sender, 'slack')]), isFoldedWithoutRun: true);
    $name = $sender->name;

    $sender->delete();
    $row = DB::table('drained_send_keys')->sole();

    expect($row->author_user_id)->toBeNull()
        ->and($row->author_name)->toBe($name)
        ->and($row->source)->toBe('slack');
});
