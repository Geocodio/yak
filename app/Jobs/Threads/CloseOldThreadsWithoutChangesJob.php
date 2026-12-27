<?php

namespace App\Jobs\Threads;

use App\Enums\BuiltInAutomation;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Threads\NothingToDo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Closes the threads of jobs that Yak started itself and that finished without changes before a verdict closed such a
 * thread ({@see NothingToDo}). No later turn closes them. A CI failure that Yak could not fix stays open for a person.
 *
 * shortcut: works through a fixed set of old threads, delete it with its schedule once none of them is open.
 */
class CloseOldThreadsWithoutChangesJob implements ShouldQueue
{
    use Queueable;

    /** Later activity means a verdict was asked for, or a person opened the thread again. */
    private const VERDICTS_SINCE = '2026-12-23 12:00:00';

    /** A close can wake a sandbox to save its work, so a run stops in time and the next one goes on. */
    private const MINUTES_PER_RUN = 4;

    public int $tries = 1;

    public int $timeout = ThreadActionJob::TIMEOUT_SECONDS;

    public function __construct()
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(NothingToDo $nothingToDo): void
    {
        $stopAt = now()->addMinutes(self::MINUTES_PER_RUN);

        $threadIds = Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open)
            ->whereNull('root_thread_id')
            ->whereNull('owner_user_id')
            ->whereNull('created_by_user_id')
            ->where('last_activity_at', '<', self::VERDICTS_SINCE)
            ->whereHas('tasks', fn (Builder $tasks) => $tasks->whereIn('source', [BuiltInAutomation::CiFailures, BuiltInAutomation::FlakyTests, BuiltInAutomation::SentryIssues]))
            ->pluck('id');

        foreach ($threadIds as $threadId) {
            if (now()->greaterThan($stopAt)) {
                return;
            }

            // Read one by one: a person can claim or close a thread while the run works.
            $thread = Thread::query()->withoutGlobalScopes()->whereKey($threadId)->first();

            if ($thread !== null) {
                rescue(fn () => $nothingToDo->closeWithoutVerdict($thread));
            }
        }
    }
}
