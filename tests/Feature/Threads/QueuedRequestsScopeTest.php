<?php

use App\Enums\SteeringMode;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function queueWaitingRequest(Thread $thread, string $text, string $source = 'thread', ?User $sender = null): PendingSteeringMessage
{
    return app(ThreadTurns::class)->steer($thread, $text, $sender, null, null, $source, null, true);
}

it("counts a person's queued message and a Slack reply as requests and Yak's own notes as none", function () {
    [$thread, $task] = threadWithTask();
    $person = queueWaitingRequest($thread, 'Rename the helper', sender: User::factory()->create());
    $slack = PendingSteeringMessage::queueFor($task, 'Can you also fix the label?', 'slack', authorName: 'Jonas Lund');
    queueWaitingRequest($thread, 'A note from Yak', 'system');
    queueWaitingRequest($thread, 'CI is red', 'ci');
    PendingSteeringMessage::queueFor($task, 'Steered at the agent', 'thread', mode: SteeringMode::Steer);

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$person->id, $slack->id])
        ->and(PendingSteeringMessage::nextRequestFor($thread)?->id)->toBe($person->id);
});

it('orders requests by position, then by id', function () {
    [$thread] = threadWithTask();
    $first = queueWaitingRequest($thread, 'one');
    $second = queueWaitingRequest($thread, 'two');
    $third = queueWaitingRequest($thread, 'three');
    $fourth = queueWaitingRequest($thread, 'four');

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$first->id, $second->id, $third->id, $fourth->id]);

    $third->forceFill(['position' => 1])->save();
    $first->forceFill(['position' => 2])->save();
    $second->forceFill(['position' => 3])->save();

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$third->id, $first->id, $second->id, $fourth->id]);
});

it('leaves out a request the agent already read', function () {
    [$thread, $task] = threadWithTask();
    $read = queueWaitingRequest($thread, 'already read');
    $waiting = queueWaitingRequest($thread, 'still waiting');
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => $read->uuid, 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Started, 'pending_steering_message_id' => $read->id]);

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$waiting->id]);
});

it('finds no request for a thread without a task', function () {
    $thread = Thread::factory()->create();

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::nextRequestFor($thread))->toBeNull();
});

it('yakNotesFor takes system and ci rows only', function () {
    [$thread, $task] = threadWithTask();
    queueWaitingRequest($thread, 'a request');
    queueWaitingRequest($thread, 'Slack reply', 'slack');
    $system = queueWaitingRequest($thread, 'system note', 'system');
    $ci = queueWaitingRequest($thread, 'ci note', 'ci');

    expect(PendingSteeringMessage::yakNotesFor($task)->pluck('id')->all())->toBe([$system->id, $ci->id]);

    $task->forceFill(['answer_only' => true])->save();

    expect(PendingSteeringMessage::yakNotesFor($task->refresh()))->toBeEmpty();
});
