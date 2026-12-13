<?php

namespace App\Services\Threads;

use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Stacks\StackBranchCleanup;
use App\Services\Stacks\StackProgress;
use App\Services\Stacks\StackThreadCloser;
use App\Services\Threads\Contracts\BrokerStreams;

/**
 * Closes a thread: its sandbox is destroyed and its channel is forgotten.
 * Yak never closes a thread on its own while its family has work left (ThreadFamilyWork).
 * A thread owned by a local machine outlives idleness and closes only when its pull request ends.
 */
class ThreadCloser
{
    /** Closes that Yak decides on its own. A person can always close by hand. */
    private const AUTOMATIC_REASONS = ['idle', 'terminal', 'pr_merged', 'pr_closed'];

    public function __construct(
        private readonly ThreadSandbox $sandbox,
        private readonly BrokerStreams $streams,
        private readonly StackThreadCloser $stackCloser,
        private readonly StackBranchCleanup $branchCleanup,
    ) {}

    public function close(Thread $thread, string $reason): void
    {
        if (! $thread->isOpen()) {
            return;
        }

        if ($reason === 'idle' && $thread->owner_side === ThreadOwnerSide::Device) {
            return;
        }

        if (in_array($reason, self::AUTOMATIC_REASONS, true) && app(ThreadFamilyWork::class)->reasonToStayOpen($thread) !== null) {
            return;
        }

        if ($thread->isRoot()) {
            $this->stackCloser->closeChildren($thread);
        }

        $this->sandbox->destroy($thread);

        $thread->forceFill([
            'status' => ThreadStatus::Closed,
            'closed_at' => now(),
            'close_reason' => $thread->close_reason === 'moved' ? 'moved' : $reason,
        ])->save();

        try {
            app(LiveActivities::class)->threadClosed($thread);
        } catch (\Throwable $exception) {
            report($exception);
        }

        $channel = "threads:{$thread->id}";
        $this->streams->unregister($channel);
        $this->streams->delete($channel);

        // The rest of the stack may have waited only for this sub-thread.
        app(StackProgress::class)->check($thread->root_thread_id);

        // An idle close keeps child branches: nothing was merged, so they may hold the only copy of the work.
        if ($thread->isRoot() && $reason !== 'idle') {
            $this->branchCleanup->deleteChildBranches($thread);
        }
    }
}
