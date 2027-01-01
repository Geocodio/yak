<?php

namespace App\Services\Sandboxes;

use App\Jobs\Sandboxes\DrainSandboxJob;
use App\Models\Thread;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lets three jobs of one kind save and delete sandboxes at the same time, one per thread. The mark of a thread says which
 * job counts for it: any other one, and a second delivery of the same one, ends at once.
 */
class SandboxJobMarks
{
    private const int AT_ONCE = 3;

    /** A job can wait behind long reviews. One that waits longer than this counts as lost and ends when it starts. */
    private const int QUEUED_SECONDS = 6 * 3600;

    /** A job that runs for this long is lost. Longer than one job may take. */
    private const int SAVING_SECONDS = DrainSandboxJob::TIMEOUT_SECONDS + 300;

    public function __construct(private readonly string $kind) {}

    /**
     * How many more jobs may start.
     *
     * @param  Collection<int, Thread>  $threads  every thread that can have a mark
     */
    public function free(Collection $threads): int
    {
        return self::AT_ONCE - $this->marked($threads)->count();
    }

    /**
     * @param  Collection<int, Thread>  $threads
     * @return Collection<int, Thread>
     */
    public function marked(Collection $threads): Collection
    {
        return $threads->filter(fn (Thread $thread): bool => $this->isMarked($thread->id));
    }

    private function isMarked(int $threadId): bool
    {
        return Cache::has($this->key($threadId));
    }

    /** The mark for a new job. Null while another one is queued or runs for the thread. */
    public function add(int $threadId): ?string
    {
        $mark = Str::random();

        return Cache::add($this->key($threadId), $mark, self::QUEUED_SECONDS) ? $mark : null;
    }

    /** Whether the job may work now. */
    public function begin(int $threadId, string $mark): bool
    {
        return $this->has($threadId, $mark)
            && Cache::add("{$this->kind}:started:{$mark}", true, self::SAVING_SECONDS)
            && Cache::put($this->key($threadId), $mark, self::SAVING_SECONDS);
    }

    /** False when the mark belongs to another job. */
    public function remove(int $threadId, string $mark): bool
    {
        return $this->has($threadId, $mark) && Cache::forget($this->key($threadId));
    }

    private function has(int $threadId, string $mark): bool
    {
        return Cache::get($this->key($threadId)) === $mark;
    }

    private function key(int $threadId): string
    {
        return "{$this->kind}:mark:{$threadId}";
    }
}
