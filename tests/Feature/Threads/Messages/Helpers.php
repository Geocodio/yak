<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

const MESSAGE_REWRITE_KEY = '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11';

/** @return array{0: Thread, 1: User, 2: TaskRun, 3: YakTask} A thread with one running turn. */
function messageRewriteBusyThread(): array
{
    [$thread, $run] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run->forceFill(['yak_task_id' => $task->id])->save();
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();

    return [$thread, User::factory()->create(['name' => 'Test person']), $run, $task];
}

function messageRewriteEndTurn(Thread $thread, TaskRun $run): void
{
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
}

function messageRewriteSendInput(string $text = 'Use the staging bucket', MessageDelivery $delivery = MessageDelivery::Steer, ?string $key = MESSAGE_REWRITE_KEY, ?string $intent = null): ThreadMessageInput
{
    return new ThreadMessageInput($text, null, $intent, $key, $delivery, null);
}
