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

function queueRequest(Thread $thread, string $text, string $source = 'thread', ?User $sender = null): PendingSteeringMessage
{
    return app(ThreadTurns::class)->steer($thread, $text, $sender, null, null, $source, null, true);
}

it("counts a person's queued message and a Slack reply as requests and Yak's own notes as none", function () {
    [$thread, $task] = threadWithTask();
    $person = queueRequest($thread, 'Rename the helper', sender: User::factory()->create());
    $slack = PendingSteeringMessage::queueFor($task, 'Can you also fix the label?', 'slack', authorName: 'Jonas Lund');
    queueRequest($thread, 'A note from Yak', 'system');
    queueRequest($thread, 'CI is red', 'ci');
    PendingSteeringMessage::queueFor($task, 'Steered at the agent', 'thread', mode: SteeringMode::Steer);

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$person->id, $slack->id])
        ->and(PendingSteeringMessage::nextRequestFor($thread)?->id)->toBe($person->id);
});

it('orders requests by position, then by id', function () {
    [$thread] = threadWithTask();
    $first = queueRequest($thread, 'one');
    $second = queueRequest($thread, 'two');
    $third = queueRequest($thread, 'three');
    $fourth = queueRequest($thread, 'four');

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$first->id, $second->id, $third->id, $fourth->id]);

    $third->forceFill(['position' => 1])->save();
    $first->forceFill(['position' => 2])->save();
    $second->forceFill(['position' => 3])->save();

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$third->id, $first->id, $second->id, $fourth->id]);
});

it('leaves out a request the agent already read', function () {
    [$thread, $task] = threadWithTask();
    $read = queueRequest($thread, 'already read');
    $waiting = queueRequest($thread, 'still waiting');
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
    queueRequest($thread, 'a request');
    queueRequest($thread, 'Slack reply', 'slack');
    $system = queueRequest($thread, 'system note', 'system');
    $ci = queueRequest($thread, 'ci note', 'ci');

    expect(PendingSteeringMessage::yakNotesFor($task)->pluck('id')->all())->toBe([$system->id, $ci->id]);

    $task->forceFill(['answer_only' => true])->save();

    expect(PendingSteeringMessage::yakNotesFor($task->refresh()))->toBeEmpty();
});
