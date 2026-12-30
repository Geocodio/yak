<?php

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use Mockery\MockInterface;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/**
 * The collaborators of a turn, with every runner command allowed and the text of each turn collected in `$sent`.
 *
 * @param  list<string>  $sent
 * @return array{commands: MockInterface, concurrency: MockInterface, sandbox: MockInterface, resolver: MockInterface}
 */
function queueRewriteFakes(array &$sent = []): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'interrupt', 'kill', 'steer')->byDefault();
    $fakes['commands']->shouldReceive('turn')->andReturnUsing(function ($thread, $uuid, $text) use (&$sent): void {
        $sent[] = $text;
    })->byDefault();

    return $fakes;
}

/**
 * A thread whose turn runs, with its head task. `$shared` marks that more than one person took part.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: Thread, 1: TaskRun, 2: YakTask}
 */
function queueRewriteThread(array $attributes = [], bool $shared = true): array
{
    $account = ClaudeAccount::factory()->create();
    $thread = Thread::factory()->create(['claude_account_id' => $account->id, 'model' => 'sonnet', ...$attributes]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'status' => TaskStatus::Running]);
    $run = TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'claude_account_id' => $account->id,
        'turn_state' => TurnState::Running,
        'started_at' => now(),
        'finished_at' => null,
    ]);
    $thread->forceFill([
        'runner_model' => 'sonnet',
        'runner_generation' => 1,
        'runner_holds_generation' => 1,
        'runner_state' => RunnerState::Busy,
        'lock_holder' => ThreadLockHolder::Sandbox,
        'lock_turn_id' => 'turn-1',
        'shared_work_started_at' => $shared ? now() : null,
    ])->save();

    return [$thread, $run, $task];
}

/**
 * Ends a turn and frees the thread, without handing over to the queue.
 */
function queueRewriteEnd(TaskRun $run, TurnState $state = TurnState::Completed): TaskRun
{
    $run->forceFill(['turn_state' => $state, 'finished_at' => now()])->save();
    Thread::query()->whereKey($run->thread_id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);

    return $run->refresh();
}

function queueRewriteMessage(YakTask $task, string $text, ?User $by = null, string $source = 'thread', SteeringMode $mode = SteeringMode::Queue): PendingSteeringMessage
{
    return PendingSteeringMessage::queueFor($task, $text, $source, mode: $mode, authorName: $by?->name, authorUserId: $by?->id);
}

function queueRewritePerson(string $name): User
{
    return User::factory()->create(['name' => $name]);
}

/**
 * The waiting requests' ids in queue order.
 *
 * @return list<int>
 */
function queueRewriteWaiting(Thread $thread): array
{
    return PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all();
}

/**
 * The runs started after the given one.
 *
 * @return list<TaskRun>
 */
function queueRewriteRunsAfter(TaskRun $run): array
{
    return TaskRun::query()->where('thread_id', $run->thread_id)->where('id', '>', $run->id)->orderBy('id')->get()->all();
}

/**
 * The payloads of the thread's recorded actions, in order.
 *
 * @return list<array<string, mixed>>
 */
function queueRewriteActions(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('sequence')->get()->pluck('payload')->all();
}
