<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Marks the main thread of every thread that has a message Claude wrote in another thread, read or still waiting, and
 * of the threads that go on from it, as Yak does for a new message.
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

        $rootId = DB::raw('coalesce(threads.root_thread_id, threads.id) as root_id');
        $marked = [];
        $found = collect([$read, $waiting])->flatMap(fn ($messages): Collection => $messages->distinct()->pluck($rootId))->unique()->values();

        // A thread that goes on from a marked stack takes its text along, and so does the one after it.
        while ($found->isNotEmpty()) {
            $next = collect();

            foreach ($found->chunk(500) as $rootIds) {
                DB::table('threads')->whereIn('id', $rootIds)->update(['holds_text_of_another_thread' => true]);
                $next = $next->concat(DB::table('threads')
                    ->join('threads as earlier', 'earlier.id', '=', 'threads.continued_from_thread_id')
                    ->where(fn ($family) => $family->whereIn('earlier.id', $rootIds)->orWhereIn('earlier.root_thread_id', $rootIds))
                    ->distinct()->pluck($rootId));
            }

            $marked += array_fill_keys($found->all(), true);
            $found = $next->unique()->reject(fn (mixed $id): bool => isset($marked[$id]))->values();
        }
    }

    public function down(): void
    {
        // Which threads were marked before is not stored, and a mark too many only keeps a thread from being read unasked.
    }
};
