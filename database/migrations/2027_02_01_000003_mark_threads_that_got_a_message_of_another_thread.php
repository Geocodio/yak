<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Marks the main thread of every thread that has a message Claude wrote in another thread, read or still waiting, as the
 * tool does for a new message.
 */
return new class extends Migration
{
    public function up(): void
    {
        $read = DB::table('thread_turn_messages')->where('thread_turn_messages.source', 'agent')
            ->join('task_runs', 'task_runs.id', '=', 'thread_turn_messages.task_run_id')
            ->join('threads', 'threads.id', '=', 'task_runs.thread_id');
        $waiting = DB::table('pending_steering_messages')->where('pending_steering_messages.source', 'agent')
            ->join('tasks', 'tasks.id', '=', 'pending_steering_messages.root_task_id')
            ->join('threads', 'threads.id', '=', 'tasks.thread_id');

        collect([$read, $waiting])
            ->flatMap(fn ($messages): Collection => $messages->distinct()->pluck(DB::raw('coalesce(threads.root_thread_id, threads.id) as root_id')))
            ->unique()
            ->chunk(500)
            ->each(fn (Collection $rootIds) => DB::table('threads')->whereIn('id', $rootIds)->update(['holds_text_of_another_thread' => true]));
    }

    public function down(): void
    {
        // Which threads were marked before is not stored, and a mark too many only keeps a thread from being read unasked.
    }
};
