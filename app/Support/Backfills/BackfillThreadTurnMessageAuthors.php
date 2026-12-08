<?php

namespace App\Support\Backfills;

use Illuminate\Support\Facades\DB;

/**
 * Fills the author of stored messages from what was kept elsewhere: a prompt
 * that carries a person's text takes the person who drove its run, a steer takes the author recorded with
 * its drained send key. Rows that already have an author are left alone.
 */
class BackfillThreadTurnMessageAuthors
{
    public function run(): void
    {
        DB::table('thread_turn_messages')
            ->whereNull('author_user_id')
            ->where('kind', 'prompt')
            ->whereNotNull('text')
            ->where('text', '!=', '')
            ->update(['author_user_id' => DB::table('task_runs')
                ->select('task_runs.driver_user_id')
                ->whereColumn('task_runs.id', 'thread_turn_messages.task_run_id')]);

        DB::table('thread_turn_messages')
            ->whereNull('author_user_id')
            ->where('kind', 'steer')
            ->update(['author_user_id' => DB::table('drained_send_keys')
                ->select('drained_send_keys.author_user_id')
                ->whereColumn('drained_send_keys.message_uuid', 'thread_turn_messages.uuid')
                ->whereNotNull('drained_send_keys.author_user_id')
                ->limit(1)]);
    }
}
