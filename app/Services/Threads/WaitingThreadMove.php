<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\Sandboxes\MoveWaitingThreadJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxJobMarks;
use App\Services\Sandboxes\SandboxServers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * A stopped sandbox ties its thread to one server. While that server is full and another one has a free place, the work
 * is pushed and the sandbox deleted, so the thread gets its place on the other server. It keeps its rank in the line.
 */
class WaitingThreadMove
{
    private const int WAIT_MINUTES = 2;

    private const int RETRY_MINUTES = 30;

    private readonly SandboxJobMarks $marks;

    public function __construct(
        private readonly SandboxServers $servers,
        private readonly WaitingPlace $places,
        private readonly SandboxCapacity $capacity,
        private readonly ThreadSandbox $sandboxes,
        private readonly IncusSandboxManager $templates,
    ) {
        $this->marks = new SandboxJobMarks('waiting-move');
    }

    /** One job for each thread that may move. It runs each minute, so a lost job only delays the move. */
    public function queue(): void
    {
        if ($this->servers->names() === [SandboxReference::LOCAL]) {
            return;
        }

        // Two runs at once would both count the free places.
        Cache::lock('waiting-move:queue', 60)->get(function (): void {
            $line = $this->places->line();
            $markable = null;

            foreach ($line as $thread) {
                if (! $this->mayMove($thread, $line)) {
                    continue;
                }

                $markable ??= $this->markable();

                if ($this->marks->free($markable) <= 0) {
                    return;
                }

                // One at a time for each server: the save starts a sandbox above the limit of the server.
                if ($this->marks->marked($markable)->contains(fn (Thread $moving): bool => $moving->sandboxServer() === $thread->sandboxServer())) {
                    continue;
                }

                if (($mark = $this->marks->add($thread->id)) !== null) {
                    MoveWaitingThreadJob::dispatch($thread->id, $mark);
                }
            }
        });
    }

    /** Runs in {@see MoveWaitingThreadJob}. Everything can have changed since it was queued. */
    public function move(int $threadId, string $mark): void
    {
        if (! $this->marks->begin($threadId, $mark)) {
            return;
        }

        try {
            $line = $this->places->line();
            $thread = $line->firstWhere('id', $threadId);

            if ($thread === null || ! $this->mayMove($thread, $line)) {
                return;
            }

            // Before the start of the sandbox, so that a worker that dies does not start it again and again.
            Cache::put(self::triedKey($threadId), true, now()->addMinutes(self::RETRY_MINUTES));

            if (! $this->sandboxes->destroyUnlessHeld($thread, isStrict: true, isStillWanted: fn (): bool => $this->isStillUseful($thread))) {
                // Something else had the sandbox for a moment, so nothing was tried.
                Cache::forget(self::triedKey($threadId));
            } elseif (! $thread->refresh()->isBoundToServer()) {
                // Under the mark, so no other move counts on the same place.
                $this->places->handOut();
            }
        } finally {
            $this->marks->remove($threadId, $mark);
        }
    }

    /** While its work was saved, somebody can have stopped the turn, and its own server can have got a place. */
    private function isStillUseful(Thread $thread): bool
    {
        return $this->places->line()->contains(fn (Thread $waiting): bool => $waiting->id === $thread->id)
            && $this->capacity->hasNoPlaceToStay($thread);
    }

    /** @param  Collection<int, Thread>  $line */
    private function mayMove(Thread $thread, Collection $line): bool
    {
        return $thread->sandbox_state === ThreadSandboxState::Stopped
            && $thread->sandbox_container !== null
            && $thread->blocked_at?->lte(now()->subMinutes(self::WAIT_MINUTES)) === true
            && ! Cache::has(self::triedKey($thread->id))
            && WipPreserver::lastFailure($thread) === null
            && $this->answers($thread->sandboxServer())
            && ! ThreadPublishGuard::hasHeldWork($thread)
            && ! $thread->isSandboxBusy(ignoresWaitingTurn: true)
            && ! $this->sandboxes->hasOpenSession($thread)
            && ! $this->sandboxes->isHeld($thread)
            && ! $this->isNeededByAnother($thread)
            && $this->canStartElsewhere($thread)
            && $this->capacity->helpsToMove($thread, $this->marks->marked($line->filter(fn (Thread $other): bool => $other->id !== $thread->id)));
    }

    /** A data copy is on the main server only, and without a current template no server makes a new sandbox. */
    private function canStartElsewhere(Thread $thread): bool
    {
        $repository = Repository::query()->withoutVisibilityScope()->where('slug', $thread->repo)->first();

        return $repository !== null
            && ! $repository->hasDatasetVersion()
            && ! empty($repository->sandbox_snapshot)
            && $this->templates->isTemplateUpToDate($repository);
    }

    /** Whether another thread shares the sandbox, or a sub-thread is about to start from it. */
    private function isNeededByAnother(Thread $thread): bool
    {
        return Thread::query()->withoutGlobalScopes()
            ->whereKeyNot($thread->id)
            ->where(fn (Builder $needs) => $needs
                ->where('sandbox_container', $thread->sandbox_container)
                ->orWhere(fn (Builder $child) => $child
                    ->where('parent_thread_id', $thread->id)
                    ->where('status', ThreadStatus::Open->value)
                    ->where(fn (Builder $starts) => $starts->whereNotNull('queued_for_slot_at')->orWhereNotNull('start_requested_at'))
                    ->where(fn (Builder $copies) => $copies->where('repo', $thread->repo)->orWhere('kind', ThreadKind::Research->value))))
            ->exists();
    }

    /**
     * Every thread that a job can work on now, also one whose turn was stopped meanwhile and that left the line.
     *
     * @return Collection<int, Thread>
     */
    private function markable(): Collection
    {
        return Thread::query()->withoutGlobalScopes()
            ->whereIn('sandbox_state', [ThreadSandboxState::Stopped->value, ThreadSandboxState::Running->value])
            ->whereNotNull('sandbox_container')
            ->get(['id', 'sandbox_host'])
            ->toBase();
    }

    private function answers(string $server): bool
    {
        return $this->servers->isReachable($server) && ! $this->servers->isPaused($server);
    }

    private static function triedKey(int $threadId): string
    {
        return "waiting-move:tried:{$threadId}";
    }
}
