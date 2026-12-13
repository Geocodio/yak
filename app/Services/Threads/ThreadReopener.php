<?php

namespace App\Services\Threads;

use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Devices\ShortLockWait;

/**
 * Opens a closed thread again. The sandbox is not rebuilt here: the next message restores it.
 */
class ThreadReopener
{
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
     * @return bool Whether this call opened the thread; false when it was already open or cannot open.
     */
    public function reopen(Thread $thread): bool
    {
        $isReopened = ShortLockWait::threadTransaction(function () use ($thread): bool {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($this->refusal($locked) !== null) {
                return false;
            }

            $locked->forceFill(['status' => ThreadStatus::Open, 'closed_at' => null, 'close_reason' => null, 'last_activity_at' => now()])->save();

            return true;
        });

        if ($isReopened) {
            $thread->refresh();
            ThreadPageRevision::bump($thread->id);
        }

        return $isReopened;
    }
}
