<?php

namespace App\Services\Threads;

use App\Enums\ThreadStatus;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackBranchCleanup;
use App\Services\Stacks\StackProgress;
use App\Services\Stacks\StackThreadCloser;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Contracts\BrokerStreams;

/**
 * Closes a thread: its sandbox is destroyed and its channel is forgotten.
 * Time never closes a thread: an unused one only loses its sandbox. Work closes by itself after a merge, and only when
 * its family has no work left (ThreadFamilyWork). A person can always close by hand.
 */
class ThreadCloser
{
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

        if ($reason === 'pr_merged' && app(ThreadFamilyWork::class)->reasonToStayOpen($thread) !== null) {
            return;
        }

        if ($thread->isRoot()) {
            $this->stackCloser->closeChildren($thread);
        }

        try {
            app(ApiRequests::class)->failForClosedThread($thread);
        } catch (\Throwable $exception) {
            report($exception);
        }

        // A run that waits for an answer ends when a person closes its thread instead of answering; a move took the run along.
        // It ends before its turn does, because a turn that is cut short counts as a failed run.
        $run = $thread->isRoot() && $thread->automation_run_id !== null
            ? AutomationRun::query()->whereKey($thread->automation_run_id)->where('thread_id', $thread->id)->whereNull('finished_at')->first()
            : null;

        if ($run !== null && ($run->asked_at !== null || app(AutomationOutcomes::class)->isAsking($thread))) {
            app(AutomationOutcomes::class)->closedWithoutAnswer($run);
        }

        app(ThreadTurns::class)->endForRemoval($thread);
        $this->sandbox->destroy($thread);

        $thread->forceFill([
            'status' => ThreadStatus::Closed,
            'closed_at' => now(),
            'close_reason' => $thread->close_reason === 'moved' ? 'moved' : $reason,
        ])->save();
        app(PublicTextChecks::class)->closeWaitingFor($thread);
        app(ThreadEventSource::class)->closed($thread, $reason);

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

        if ($thread->isRoot()) {
            $this->branchCleanup->deleteChildBranches($thread);
        }
    }
}
