<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Yak saved each daily digest of automations as a thread of its own. Nobody has to act on one, so they leave the list of
 * open threads. One that a person wrote in stays open. They never had a sandbox, so there is nothing else to clean up.
 */
return new class extends Migration
{
    public function up(): void
    {
        $digests = DB::table('threads')->where('status', 'open')
            ->whereIn('id', DB::table('tasks')->where('source', 'automation_digest')->whereNotNull('thread_id')->select('thread_id'))
            ->pluck('id');

        foreach ($digests as $id) {
            $isAnswered = DB::table('task_runs')->where('thread_id', $id)->count() > 1
                || DB::table('pending_steering_messages')->whereIn('root_task_id', DB::table('tasks')->where('thread_id', $id)->select('id'))->exists();

            if (! $isAnswered) {
                DB::table('threads')->where('id', $id)->update(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'digest_ended']);
            }
        }
    }

    public function down(): void
    {
        DB::table('threads')->where('close_reason', 'digest_ended')->update(['status' => 'open', 'closed_at' => null, 'close_reason' => null]);
    }
};
