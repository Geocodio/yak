<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\SiblingBlockPublisher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rewrites the sibling block of every open pull request of a thread and its family. Each pull request gets a job of its
 * own, so a large family fits the time of a worker, and one that GitHub refuses does not keep the others from theirs.
 */
class RefreshSiblingBlocksJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * @param  ?int  $rowId  the pull request to write; without it the job hands out one job for each
     */
    public function __construct(public readonly int $threadId, public readonly ?int $rowId = null)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->rowId() === null ? (string) $this->threadId : "row:{$this->rowId()}";
    }

    public function handle(SiblingBlockPublisher $publisher): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null) {
            return;
        }

        $rows = $publisher->openRows($thread);

        if ($this->rowId() === null) {
            $rows->each(fn (ThreadRepository $row) => self::dispatch($thread->id, $row->id));

            return;
        }

        // It may have ended while the job waited.
        $rows->where('id', $this->rowId())->each(fn (ThreadRepository $row) => $publisher->publish($row));
    }

    /** A job that the previous release queued has no row, not even an empty one. */
    private function rowId(): ?int
    {
        return $this->rowId ?? null;
    }
}
