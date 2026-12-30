<?php

namespace App\Services\Threads;

use App\Enums\QueuePauseReason;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RecordThreadStatesJob;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use App\Services\Threads\Decisions\ThreadDecisions;

/**
 * The queue's pause state and order. A pause is stored only while a request waits in a thread with shared work: a
 * stop or a failure with nothing waiting, or in a thread with one person, leaves no trace. Anyone who can drive the
 * thread may resume or reorder, and the change is recorded under their name. A pause for an open decision lifts only
 * when someone answers the decision: Resume is refused and nothing that clears a pause touches it.
 */
class ThreadQueue
{
    public const QUEUE_CHANGED_SENTENCE = 'The queue changed. Try again.';

    public function isPaused(Thread $thread): bool
    {
        return $thread->queue_paused_reason !== null;
    }

    /**
     * Pauses the queue when a request waits in a thread with shared work. The caller holds the thread row lock. A
     * queue that is already paused keeps its first reason and person. Alone, nothing is stored: the waiting request
     * runs after the person's next completed turn, or at once with Resume. Returns whether the queue is paused now.
     */
    public function pauseLocked(Thread $locked, QueuePauseReason $reason, ?User $by): bool
    {
        if ($locked->queue_paused_reason !== null) {
            return true;
        }

        if (! $locked->hasSharedWork() || ! PendingSteeringMessage::queuedRequestsFor($locked)->reorder()->exists()) {
            return false;
        }

        $this->writePause($locked, ['queue_paused_reason' => $reason, 'queue_paused_by_user_id' => $by?->id, 'queue_paused_at' => now()]);

        return true;
    }

    /**
     * {@see pauseLocked()}, taking the thread row lock first.
     */
    public function pause(Thread $thread, QueuePauseReason $reason, ?User $by): bool
    {
        return ShortLockWait::threadTransaction(fn (): bool => $this->pauseLocked(Thread::query()->lockForUpdate()->findOrFail($thread->id), $reason, $by));
    }

    /**
     * Holds the queue for an open decision, whatever paused it before. Only an answer or a withdrawal lifts it. The caller holds the
     * thread row lock and has checked that the thread has shared work and a held request.
     */
    public function pauseForDecisionLocked(Thread $locked, ?User $by): void
    {
        if ($locked->queue_paused_reason === QueuePauseReason::Decision) {
            return;
        }

        $this->writePause($locked, ['queue_paused_reason' => QueuePauseReason::Decision, 'queue_paused_by_user_id' => $by?->id, 'queue_paused_at' => now()]);
    }

    /**
     * Lifts a pause that an open decision holds, and no other. The caller holds the thread row lock.
     */
    public function liftDecisionPauseLocked(Thread $locked): void
    {
        if ($locked->queue_paused_reason === QueuePauseReason::Decision) {
            $this->writePause($locked, ['queue_paused_reason' => null, 'queue_paused_by_user_id' => null, 'queue_paused_at' => null]);
        }
    }

    /**
     * Clears the pause once no request waits, so a pause never outlives the requests it held back. The caller holds
     * the thread row lock.
     */
    public function clearWhenNothingWaits(Thread $locked): void
    {
        if ($locked->queue_paused_reason === QueuePauseReason::Decision) {
            return;
        }

        if ($locked->queue_paused_reason !== null && ! PendingSteeringMessage::queuedRequestsFor($locked)->reorder()->exists()) {
            $this->writePause($locked, ['queue_paused_reason' => null, 'queue_paused_by_user_id' => null, 'queue_paused_at' => null]);
        }
    }

    /**
     * Lifts the pause, records who did it (nobody when Yak goes on by itself), and starts the next request when nothing runs.
     */
    public function resume(Thread $thread, ?User $user): void
    {
        $wasPaused = ShortLockWait::threadTransaction(function () use ($thread): bool {
            $locked = Thread::query()->lockForUpdate()->findOrFail($thread->id);
            $wasPaused = $locked->queue_paused_reason !== null;

            if ($locked->queue_paused_reason === QueuePauseReason::Decision) {
                throw new ThreadActionRefused('decision_waits', ThreadDecisions::DECISION_WAITS_SENTENCE, [], 409);
            }

            if ($wasPaused) {
                $this->writePause($locked, ['queue_paused_reason' => null, 'queue_paused_by_user_id' => null, 'queue_paused_at' => null]);
            }

            return $wasPaused;
        });

        if ($wasPaused && $user !== null) {
            $this->announce($thread, 'queue.resumed', $user);
        }

        app(QueuedMessageRunner::class)->startNext($thread->refresh());
    }

    /**
     * Writes the waiting requests' order and records the request that climbed furthest, without an owner when it is the
     * actor's own. `$ids` must be exactly the waiting requests, each once.
     *
     * @param  list<int>  $ids
     *
     * @throws ThreadActionRefused when the queue changed since the person saw it
     */
    public function reorder(Thread $thread, User $user, array $ids): void
    {
        /** @var array{authorUserId: ?int, authorName: ?string, text: string}|null $moved */
        $moved = null;

        ShortLockWait::threadTransaction(function () use ($thread, $user, $ids, &$moved): void {
            $locked = Thread::query()->lockForUpdate()->findOrFail($thread->id);
            $waiting = PendingSteeringMessage::queuedRequestsFor($locked)->lockForUpdate()->get()->keyBy('id');
            $current = $waiting->keys()->map(fn (int|string $id): int => (int) $id)->values()->all();
            $sorted = $ids;
            sort($sorted);
            $expected = $current;
            sort($expected);

            if ($sorted !== $expected) {
                throw new ThreadActionRefused('queue_changed', self::QUEUE_CHANGED_SENTENCE, [], 409);
            }

            $furthest = 0;

            foreach ($ids as $index => $id) {
                $request = $waiting->get($id) ?? throw new ThreadActionRefused('queue_changed', self::QUEUE_CHANGED_SENTENCE, [], 409);
                $request->forceFill(['position' => $index + 1])->saveQuietly();
                $climbed = (int) array_search($id, $current, true) - $index;

                if ($climbed > $furthest) {
                    $furthest = $climbed;
                    $isOwn = $request->author_user_id === $user->id;
                    $moved = ['authorUserId' => $isOwn ? null : $request->author_user_id, 'authorName' => $isOwn ? null : $request->author_name, 'text' => $request->shownText()];
                }
            }

            ThreadShowChanged::publish($locked->id);
        });

        if ($moved !== null) {
            $this->announce($thread, 'queue.reordered', $user, [
                'forUser' => $moved['authorUserId'] === null ? null : User::query()->find($moved['authorUserId']),
                'forName' => $moved['authorName'],
                'text' => $moved['text'],
            ]);
        }
    }

    /**
     * Puts one waiting request first and keeps the others in their order. Records nothing.
     */
    public function moveToFront(Thread $thread, PendingSteeringMessage $request): void
    {
        ShortLockWait::threadTransaction(function () use ($thread, $request): void {
            $locked = Thread::query()->lockForUpdate()->findOrFail($thread->id);
            $waiting = PendingSteeringMessage::queuedRequestsFor($locked)->lockForUpdate()->get();
            $ordered = $waiting->where('id', $request->id)->concat($waiting->where('id', '!=', $request->id))->values();

            foreach ($ordered as $index => $row) {
                $row->forceFill(['position' => $index + 1])->saveQuietly();
            }

            ThreadShowChanged::publish($locked->id);
        });
    }

    /**
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string}  $extra
     */
    private function announce(Thread $thread, string $kind, User $actor, array $extra = []): void
    {
        try {
            app(ThreadActions::class)->record($thread, $kind, $actor, $extra);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Writes the pause columns on the locked row and its model without saving anything else the caller changed.
     *
     * @param  array<string, mixed>  $values
     */
    private function writePause(Thread $locked, array $values): void
    {
        Thread::query()->whereKey($locked->id)->update(array_map(fn (mixed $value): mixed => $value instanceof QueuePauseReason ? $value->value : $value, $values));
        $locked->forceFill($values)->syncOriginalAttributes(array_keys($values));
        ThreadShowChanged::publish($locked->id);
        // The query fires no saved event, which queues this pass for other changes.
        RecordThreadStatesJob::dispatchFor($locked->id);
    }
}
