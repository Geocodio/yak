<?php

namespace App\Jobs\Threads;

use App\Enums\StepHoldAnswer;
use App\Enums\ThreadStatus;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads the write access of a thread's people from GitHub while one of its steps is held or an answer to one is still on
 * its way, or its settings check stopped it, so the card, Needs you, a typed reply and the delivery of that answer know who may answer without a page
 * asking first. It then sets the rule of holds that waited for that access. The schedule runs it again every few minutes
 * meanwhile, which keeps the answers younger than they take to go stale.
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

        if ($thread === null || (! StepHold::gateClosedFor($thread->id) && ! SettingsBaseline::changedOnce($thread)) || ($repository = Repository::query()->where('slug', $thread->repo)->first()) === null) {
            return;
        }

        foreach (HoldAnswerers::peopleToRead($thread) as $person) {
            $access->refresh($repository, $person, self::REFRESH_AFTER_SECONDS);
        }

        HoldAnswerers::settlePending($thread);

        RemoteAudience::forThread($thread)->notify();
    }

    /**
     * Every open thread with an open held step or an answer to one that has not reached Claude, or that its
     * settings check stopped. A closed thread answers nothing; one that opens again is read on the next run.
     */
    public static function dispatchForOpenHolds(): void
    {
        StepHold::query()
            ->where(fn ($query) => $query->whereNull('answer')->orWhere(fn ($unsent) => $unsent->whereIn('answer', StepHoldAnswer::REPLIED_TO_CLAUDE)->whereNull('reply_sent_at')))
            ->distinct()->pluck('thread_id')
            ->concat(Thread::query()->withoutVisibilityScope()->whereNotNull('settings_changed_at')->pluck('id'))
            ->unique()->each(function (int $threadId): void {
                $thread = Thread::query()->withoutVisibilityScope()->where('status', ThreadStatus::Open)->find($threadId);

                if ($thread !== null) {
                    HoldAnswerers::refreshSoon($thread);
                }
            });
    }
}
