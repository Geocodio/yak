<?php

use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;

/** A turn of a thread in the given state. */
function stackViewRun(Thread $thread, TurnState $state = TurnState::Running): TaskRun
{
    $task = $thread->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    return TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => $state]);
}

/** A private thread that a second person was given. */
function stackViewShare(Thread $thread, User $guest): void
{
    $thread->shares()->create(['user_id' => $guest->id]);
}

/** A file in the shared folder of the thread of `$task`, with its bytes on the faked disk. */
function stackViewShared(YakTask $task, string $name, string $content = 'The text', array $attributes = []): Artifact
{
    $file = Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id, 'disk_path' => "shared/{$task->id}/{$name}", ...$attributes]);
    Storage::disk('artifacts')->put((string) $file->disk_path, $content);

    return $file;
}
