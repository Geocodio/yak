<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;

/** A sub-thread of `$parent` with its task. */
function stackNewsChild(Thread $parent, array $attributes = [], ?User $asker = null): Thread
{
    $child = Thread::factory()->child($parent)->create($attributes);
    YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $asker?->id]);

    return $child;
}

/** A turn of the thread on its first task. */
function stackNewsRun(Thread $thread, TurnState $state = TurnState::Completed, array $attributes = []): TaskRun
{
    $task = $thread->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $thread->id]);

    return TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => $state, ...$attributes]);
}

/** A running turn that works from words this person typed. */
function stackNewsAskedTurn(Thread $thread, User $person, string $source = 'thread'): TaskRun
{
    $run = stackNewsRun($thread, TurnState::Running, ['driver_user_id' => $person->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Please do it', 'source' => $source, 'author_user_id' => $person->id, 'author_name' => $person->name]);

    return $run;
}

/** A result or failure that a sub-thread sent to its parent and that waits for delivery. */
function stackNewsReport(Thread $child, string $text, StackThreadMessageKind $kind = StackThreadMessageKind::Result, array $attributes = []): StackThreadMessage
{
    return StackThreadMessage::factory()->create([
        'root_thread_id' => $child->root_thread_id,
        'from_thread_id' => $child->id,
        'to_thread_id' => $child->parent_thread_id,
        'kind' => $kind,
        'text' => $text,
        'queued_at' => now(),
        ...$attributes,
    ]);
}

/** Puts a thread under the limits of a public repository. */
function stackNewsLimit(Thread $thread): Thread
{
    Thread::query()->whereKey($thread->id)->update(['has_public_repo_limits' => true]);

    return $thread->refresh();
}
