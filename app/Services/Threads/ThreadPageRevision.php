<?php

namespace App\Services\Threads;

use Illuminate\Support\Facades\DB;

/**
 * A counter on the thread that a card with its own data bumps when that data
 * changes. The count is part of {@see ThreadShowChanged::key()}, so a bump makes
 * every open thread page load the page props again.
 */
class ThreadPageRevision
{
    public static function bump(int $threadId): void
    {
        DB::table('threads')->where('id', $threadId)->increment('page_revision');

        ThreadShowChanged::publish($threadId);
    }
}
