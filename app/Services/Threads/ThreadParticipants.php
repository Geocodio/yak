<?php

namespace App\Services\Threads;

use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Tracks who has acted in a thread. The second person to act marks the moment
 * the thread became shared; attribution marks only show for work after it.
 */
class ThreadParticipants
{
    /**
     * Adds the person to the thread if missing. The thread row is locked while
     * the next position is read, so two people acting together get different
     * positions. A null user (no Yak account) is ignored.
     */
    public function record(Thread $thread, ?User $user, ?CarbonInterface $at = null): void
    {
        if ($user === null) {
            return;
        }

        DB::transaction(function () use ($thread, $user, $at): void {
            $locked = Thread::query()->withoutGlobalScopes()->whereKey($thread->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            // Locking reads see the latest committed rows even inside a caller's snapshot.
            $existing = ThreadParticipant::query()->where('thread_id', $locked->id)->lockForUpdate()->get();

            if ($existing->contains('user_id', $user->id)) {
                return;
            }

            $position = (int) $existing->max('position') + 1;
            $at ??= now();

            $inserted = ThreadParticipant::query()->insertOrIgnore([
                'thread_id' => $locked->id,
                'user_id' => $user->id,
                'position' => $position,
                'first_acted_at' => $at,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 1 && $position === 2 && $locked->shared_work_started_at === null) {
                $locked->forceFill(['shared_work_started_at' => $at])->save();
                $thread->setAttribute('shared_work_started_at', $locked->shared_work_started_at);
                $thread->syncOriginalAttribute('shared_work_started_at');
            }
        });
    }

    /**
     * Records the person after the work they did is already committed: a lock timeout or deadlock here is
     * reported and swallowed, so it can never fail the request or skip the steps after it. The lock wait is short, and
     * it is called with no transaction open.
     */
    public function recordQuietly(Thread $thread, ?User $user): void
    {
        try {
            ShortLockWait::transaction(fn () => $this->record($thread, $user));
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function positionOf(Thread $thread, ?User $user): ?int
    {
        if ($user === null) {
            return null;
        }

        $position = ThreadParticipant::query()->where('thread_id', $thread->id)->where('user_id', $user->id)->value('position');

        return $position === null ? null : (int) $position;
    }
}
