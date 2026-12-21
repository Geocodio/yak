<?php

namespace App\Services\Threads;

use App\Console\Commands\CloseQuietRepliesCommand;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Devices\ShortLockWait;
use Carbon\CarbonImmutable;

/**
 * Opens a closed thread again. The sandbox is not rebuilt here: the next message restores it.
 * A thread that closed because everything merged also opens by a reply for a quiet day after its last activity, and
 * closes again once it has been quiet that long ({@see CloseQuietRepliesCommand}).
 */
class ThreadReopener
{
    public const REPLY_HOURS = 24;

    /**
     * Until when a reply opens this closed thread again, or null when only Open again can.
     */
    public function replyUntil(Thread $thread): ?CarbonImmutable
    {
        if ($thread->is_legacy || $thread->close_reason !== 'pr_merged' || $this->refusal($thread) !== null) {
            return null;
        }

        $lastActivity = collect([$thread->closed_at, $thread->last_activity_at])->filter()->max();
        $until = $lastActivity?->addHours(self::REPLY_HOURS);

        return $until !== null && $until->isFuture() ? $until : null;
    }

    /**
     * Why a closed thread cannot be opened again, or null when it can.
     */
    public function refusal(Thread $thread): ?string
    {
        if ($thread->isOpen()) {
            return 'This thread is already open.';
        }

        if ($thread->close_reason === 'moved') {
            return 'This thread moved to another thread. Open that one instead.';
        }

        if ($thread->isChild() && ! $thread->rootThread()->isOpen()) {
            return 'Open the main thread again first.';
        }

        return null;
    }

    /**
     * @param  bool  $isByReply  a reply opened it, so it closes again after a quiet day
     * @return bool Whether this call opened the thread; false when it was already open or cannot open.
     */
    public function reopen(Thread $thread, bool $isByReply = false): bool
    {
        $isReopened = ShortLockWait::threadTransaction(function () use ($thread, $isByReply): bool {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($this->refusal($locked) !== null) {
                return false;
            }

            $locked->forceFill(['status' => ThreadStatus::Open, 'closed_at' => null, 'close_reason' => null, 'last_activity_at' => now(), 'reopened_by_reply_at' => $isByReply ? now() : null])->save();

            return true;
        });

        if ($isReopened) {
            $thread->refresh();
            ThreadPageRevision::bump($thread->id);
        }

        return $isReopened;
    }
}
