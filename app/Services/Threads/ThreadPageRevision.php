<?php

namespace App\Services\Threads;

use Illuminate\Support\Facades\DB;
use Throwable;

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

    /**
     * For a change of who can see the thread: the main thread decides that for all its sub-threads, and the open page
     * of a person who lost access closes only when it reads again.
     */
    public static function bumpFamily(int $rootId): void
    {
        foreach (DB::table('threads')->where('id', $rootId)->orWhere('root_thread_id', $rootId)->pluck('id') as $threadId) {
            self::bump((int) $threadId);
        }
    }

    /**
     * Tells the page of every thread that holds the pull request, and of the main thread each of them belongs to, that
     * a review of it changed. A main thread's page shows the reviews of its sub-threads' pull requests.
     */
    public static function bumpForPullRequest(?string $pullRequestUrl): void
    {
        if ($pullRequestUrl === null || $pullRequestUrl === '') {
            return;
        }

        // Telling the pages is never a reason for the save that caused it to fail; they catch up with the next event.
        try {
            $holders = DB::table('thread_repositories')->where('pull_request_url', $pullRequestUrl)->pluck('thread_id')->unique()->all();

            if ($holders === []) {
                return;
            }

            $roots = DB::table('threads')->whereIn('id', $holders)->whereNotNull('root_thread_id')->pluck('root_thread_id')->all();

            foreach (array_unique([...$holders, ...$roots]) as $threadId) {
                self::bump((int) $threadId);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
