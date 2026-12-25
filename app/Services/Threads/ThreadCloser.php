<?php

namespace App\Services\Threads;

use App\Enums\ThreadStatus;
use App\Jobs\Threads\FinishFixTurnJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackBranchCleanup;
use App\Services\Stacks\StackProgress;
use App\Services\Stacks\StackThreadCloser;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Secrets\ThreadSecrets;

/**
 * Closes a thread: its sandbox is destroyed and its channel is forgotten.
 * Time never closes a thread: an unused one only loses its sandbox. Work closes by itself after a merge, and only when
 * its family has no work left (ThreadFamilyWork) and neither the agent nor the person who merged keeps it open, or when a job that Yak started found nothing to do (NothingToDo). A person can always close by hand.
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

        $familyWork = app(ThreadFamilyWork::class);

        if ($reason === 'pr_merged' && ($familyWork->reasonToStayOpen($thread) !== null || $familyWork->isKeptOpenAfterMerge($thread))) {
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

        app(ThreadTurns::class)->endForRemoval($thread);
        $this->sandbox->destroy($thread);
        app(AutomationOutcomes::class)->threadGoesAway($thread);

        $thread->forceFill([
            'status' => ThreadStatus::Closed,
            'closed_at' => now(),
            'close_reason' => $thread->close_reason === 'moved' ? 'moved' : $reason,
        ])->save();
        // Only now: the sandbox pushed its last work above, and that push is checked for the keys.
        app(ThreadSecrets::class)->threadClosed($thread);
        // Only now: a closed thread sends no notice that its review cannot go on.
        ThreadRepository::query()->where('thread_id', $thread->id)->whereNotNull('review_fix_run_id')->distinct()->pluck('review_fix_run_id')
            ->each(fn (int $runId) => rescue(fn () => FinishFixTurnJob::dispatch($runId)));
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
