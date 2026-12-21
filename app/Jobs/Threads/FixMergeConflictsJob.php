<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Enums\TaskRunKind;
use App\Enums\ThreadOwnerSide;
use App\Exceptions\ThreadActionRefused;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\HeldStepWaits;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Starts the turn that resolves the merge conflicts of one pull request, once the thread is free and GitHub still
 * reports them. The sandbox keeps its tree: the turn merges into the work that is there.
 */
class FixMergeConflictsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    /** Waiting for the thread is not a failure, so only exceptions count. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public function __construct(public readonly int $threadRepositoryId)
    {
        $this->onQueue('yak-claude');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadRepositoryId;
    }

    public function uniqueFor(): int
    {
        return 21600;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(ThreadTurns $turns, ThreadSandbox $sandbox, AppService $github, PullRequestFacts $facts, ConflictFixes $fixes): void
    {
        $row = ThreadRepository::query()->find($this->threadRepositoryId);

        if ($row === null || $row->conflict_fix_state?->isWaiting() !== true) {
            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $headTask = $thread?->headTask();

        if ($thread === null || $headTask === null || ! $thread->isOpen() || $thread->owner_side === ThreadOwnerSide::Device || ! $row->hasOpenPullRequest() || $row->pull_request_number === null) {
            $fixes->drop($row);

            return;
        }

        // The sandbox is held while the turn before this one is still being pushed.
        if (ThreadTurns::activeTurn($thread) !== null || $sandbox->isHeld($thread)) {
            $this->release(10);

            return;
        }

        // A held step waits for a person, which can take days: the fix waits in the thread's queue and keeps no sandbox awake.
        if (StepHold::gateClosedFor($thread->id)) {
            $this->park($turns, $thread, $row);

            return;
        }

        $repoFullName = Repository::githubNameFor($row->repo);
        $pullRequest = $github->getPullRequest((int) config('yak.channels.github.installation_id'), $repoFullName, $row->pull_request_number);

        // GitHub works the answer out after each push, and says nothing until then.
        if (($pullRequest['mergeable'] ?? null) === null) {
            $this->release(15);

            return;
        }

        $facts->recordPullRequest($pullRequest + ['number' => $row->pull_request_number], $repoFullName);
        $row->refresh()->forceFill(['pull_request_mergeable_state' => (string) ($pullRequest['mergeable_state'] ?? 'unknown')]);

        if ($row->pull_request_mergeable_state !== 'dirty') {
            $fixes->foundNone($row, $thread);

            return;
        }

        if (! $sandbox->ensureAwake($thread)->ready) {
            $this->release(60);

            return;
        }

        try {
            $run = $turns->start($headTask, RepositoryTurnPrompts::mergeConflicts($row, $fixes->baseOf($row)), null, null, TaskRunKind::RepositoryEvent);
        } catch (HeldStepWaits) {
            $this->park($turns, $thread, $row);

            return;
        } catch (ThreadBusy) {
            $this->release(10);

            return;
        } catch (ThreadNotOwnedByYak|ThreadActionRefused $exception) {
            Log::channel('yak')->info('The merge conflict fix could not start', ['thread_repository_id' => $row->id, 'reason' => $exception->getMessage()]);
            $fixes->drop($row);

            return;
        }

        $fixes->started($row, $thread, $run);
    }

    /**
     * The state of the fix stays waiting; the job looks at the thread and the pull request again after the answer.
     */
    private function park(ThreadTurns $turns, Thread $thread, ThreadRepository $row): void
    {
        $turns->queueHeldStart($thread, $this, 'Merge conflicts on ' . RepositoryTurnPrompts::pullRequestReference($row));
    }

    public function failed(?\Throwable $exception): void
    {
        $row = ThreadRepository::query()->find($this->threadRepositoryId);

        if ($row?->conflict_fix_state?->isWaiting() === true) {
            app(ConflictFixes::class)->drop($row);
        }
    }
}
