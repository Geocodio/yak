<?php

namespace App\Jobs\Threads;

use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Holds\HoldAnswerers;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads the write access of a thread's owner and participants from GitHub while one of its steps is held, so the card,
 * Needs you and a typed reply know who may answer without a page asking first. The schedule runs it again every few
 * minutes while the hold is open, which keeps the answers younger than they take to go stale.
 */
class RefreshHoldAnswerersJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** An answer younger than this is kept; the schedule's interval is shorter than the cache's freshness. */
    public const REFRESH_AFTER_SECONDS = 240;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    public function handle(GitHubWriteAccess $access): void
    {
        $thread = Thread::query()->withoutVisibilityScope()->find($this->threadId);

        if ($thread === null || ! StepHold::isOpenIn($thread->id) || ($repository = Repository::query()->where('slug', $thread->repo)->first()) === null) {
            return;
        }

        foreach (HoldAnswerers::threadPeople($thread) as $person) {
            $access->refresh($repository, $person, self::REFRESH_AFTER_SECONDS);
        }

        RemoteAudience::forThread($thread)->notify();
    }

    /**
     * Every thread with an open held step.
     */
    public static function dispatchForOpenHolds(): void
    {
        StepHold::query()->whereNull('answer')->distinct()->pluck('thread_id')->each(function (int $threadId): void {
            $thread = Thread::query()->withoutVisibilityScope()->find($threadId);

            if ($thread !== null) {
                HoldAnswerers::refreshSoon($thread);
            }
        });
    }
}
