<?php

use App\Enums\SteeringMode;
use App\Enums\StepHoldAnswer;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

function heldRunningThread(): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $hold];
}

it('keeps a forwarded email note waiting while a step is held and delivers it after the answer', function () {
    [$thread] = heldRunningThread();

    $note = app(ThreadTurns::class)->steer($thread, 'Forwarded note', null, null, source: 'email');

    expect($note->refresh()->mode)->toBe(SteeringMode::Queue)
        ->and(ThreadTurnMessage::query()->where('uuid', $note->uuid)->exists())->toBeFalse();

    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null);

    expect(app(SteeringDelivery::class)->deliver($thread, $note))->toBeTrue()
        ->and(ThreadTurnMessage::query()->where('uuid', $note->uuid)->exists())->toBeTrue();
});

it('delivers a hold answer while a step is held and keeps its intent on the turn message', function () {
    [$thread] = heldRunningThread();

    $answer = app(ThreadTurns::class)->steer($thread, 'Go on', null, null, source: 'thread', intent: 'held_step');

    expect($answer->refresh()->mode)->toBe(SteeringMode::Steer)
        ->and(ThreadTurnMessage::query()->where('uuid', $answer->uuid)->value('intent'))->toBe('held_step');
});

it('does not drain a Yak note into a new prompt while a step is held', function () {
    [$thread] = heldRunningThread();
    $task = $thread->headTask();
    $note = PendingSteeringMessage::query()->create(['root_task_id' => $task->rootTask()->id, 'text' => 'A note', 'source' => 'system', 'mode' => SteeringMode::Queue, 'uuid' => (string) Str::uuid()]);

    expect(PendingSteeringMessage::yakNotesFor($task))->toHaveCount(0);

    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null);

    expect(PendingSteeringMessage::yakNotesFor($task->refresh())->pluck('id')->all())->toBe([$note->id]);
});
