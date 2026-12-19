<?php

namespace App\Services\Threads\PullRequests;

use App\Enums\ConflictFixState;
use App\Enums\ThreadOwnerSide;
use App\Enums\TurnState;
use App\Http\Resources\ThreadQuestionData;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\FixMergeConflictsJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\TaskLogger;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadTurns;
use Throwable;

/**
 * Has Yak resolve the merge conflicts of a thread's pull request, by itself when GitHub reports them or because a
 * person asked. The row says where the fix stands (`conflict_fix_state`), which the thread page shows.
 *
 * Yak tries a commit once by itself: when its turn leaves the conflicts in place, the next try needs another commit on
 * the branch or a person who asks.
 */
class ConflictFixes
{
    /** The task log entry of a finished fix; the milestones of its run are drawn from it. */
    public const PUSHED_LOG_MESSAGE = 'Merge conflict fix pushed';

    public function __construct(private readonly ThreadActions $actions, private readonly SandboxManager $sandboxes) {}

    /**
     * GitHub says that the pull request conflicts with its base branch.
     */
    public function notice(ThreadRepository $row): void
    {
        // A fix that already waits gets its job again, in case the first one was lost; a job that is still there absorbs it.
        if ($row->conflict_fix_state?->isWaiting() === true) {
            FixMergeConflictsJob::dispatch($row->id);

            return;
        }

        if (! $this->mayFixByItself($row)) {
            return;
        }

        $this->queue($row, ConflictFixState::Noticed);
    }

    public function ask(ThreadRepository $row, Thread $thread, ?User $person): void
    {
        if ($row->conflict_fix_state === ConflictFixState::Asked || $this->isFixing($row)) {
            return;
        }

        $this->actions->record($thread, 'conflicts.fix_requested', $person, ['isAlwaysShown' => true]);
        $this->queue($row, ConflictFixState::Asked);
    }

    public function started(ThreadRepository $row, Thread $thread, TaskRun $run): void
    {
        $isNoticed = $row->conflict_fix_state === ConflictFixState::Noticed;

        $row->forceFill([
            'conflict_fix_state' => ConflictFixState::Fixing,
            'conflict_fix_run_id' => $run->id,
            'conflict_fix_head_sha' => $row->pull_request_head_sha ?? $row->last_pushed_sha,
        ])->save();

        if ($isNoticed) {
            $this->actions->recordByYak($thread, 'conflicts.found', $this->baseOf($row));
        }
    }

    /**
     * The conflicts were gone before Yak got to them. Only a person who asked has to hear it.
     */
    public function foundNone(ThreadRepository $row, Thread $thread): void
    {
        if ($row->conflict_fix_state === ConflictFixState::Asked) {
            $this->actions->recordByYak($thread, 'conflicts.none_left', $this->baseOf($row));
        }

        $this->drop($row);
    }

    /**
     * Nobody works on the conflicts any more.
     */
    public function drop(ThreadRepository $row): void
    {
        $row->forceFill(['conflict_fix_state' => null])->save();
    }

    /**
     * The work after the fix's turn is done and its commits are on GitHub, so what the thread shows next is the result.
     */
    public function afterTurn(TaskRun $run): void
    {
        $row = ThreadRepository::query()->where('conflict_fix_run_id', $run->id)->where('conflict_fix_state', ConflictFixState::Fixing)->first();
        $thread = $run->thread;

        if ($row === null || $thread === null) {
            return;
        }

        $pushedSha = $row->last_pushed_sha !== $row->conflict_fix_head_sha ? $row->last_pushed_sha : null;

        if ($pushedSha !== null && $run->task !== null) {
            $isResolved = $this->containsBase($thread, $row);
            TaskLogger::info($run->task, self::PUSHED_LOG_MESSAGE, ['run_id' => $run->id, 'sha' => $pushedSha, 'resolved' => $isResolved]);

            // A push that left the conflicts in place would otherwise start the next try by itself, without an end.
            if (! $isResolved) {
                $row->conflict_fix_head_sha = $pushedSha;
            }
        }

        $this->drop($row);

        if ($pushedSha !== null && $row->pull_request_number !== null) {
            RefreshPullRequestMergeabilityJob::dispatch(Repository::githubNameFor($row->repo), $row->pull_request_number);
        }
    }

    public static function isWaitingIn(Thread $thread): bool
    {
        return ThreadRepository::query()->where('thread_id', $thread->id)->whereIn('conflict_fix_state', [ConflictFixState::Noticed, ConflictFixState::Asked])->exists();
    }

    /** Whether Yak is on the conflicts of this pull request: the fix waits, runs, or is being pushed. */
    public static function isActive(ThreadRepository $row): bool
    {
        return $row->conflict_fix_state?->isWaiting() === true || self::progressOf($row) !== null;
    }

    /**
     * Whether the fix's turn still runs, or ended and its commits are on their way to GitHub.
     *
     * @return 'fixing'|'pushing'|null
     */
    public static function progressOf(ThreadRepository $row): ?string
    {
        if ($row->conflict_fix_state !== ConflictFixState::Fixing) {
            return null;
        }

        $run = TaskRun::query()->find($row->conflict_fix_run_id);

        return match (true) {
            $run === null => null,
            in_array($run->turn_state, ThreadTurns::ACTIVE_STATES, true) => 'fixing',
            // The after-turn work has its own time limit; past it, its worker is gone and nobody pushes any more.
            $run->turn_state === TurnState::Completed && $run->finished_at?->gt(now()->subMinutes(35)) === true => 'pushing',
            default => null,
        };
    }

    public function baseOf(ThreadRepository $row): string
    {
        return $row->pull_request_base_branch ?? Repository::query()->where('slug', $row->repo)->value('default_branch') ?? 'main';
    }

    private function queue(ThreadRepository $row, ConflictFixState $state): void
    {
        $row->forceFill(['conflict_fix_state' => $state])->save();
        FixMergeConflictsJob::dispatch($row->id);
    }

    private function isFixing(ThreadRepository $row): bool
    {
        return self::progressOf($row) !== null;
    }

    /**
     * Yak leaves the conflicts to a person while the thread waits for one: a computer drives it, someone stopped it, or
     * it has an open question or a block.
     */
    private function mayFixByItself(ThreadRepository $row): bool
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $head = $row->pull_request_head_sha ?? $row->last_pushed_sha;

        return $thread !== null
            && $row->isChangesRepo()
            && $row->branch !== null
            && $row->hasOpenPullRequest()
            && $head !== null
            && $row->conflict_fix_head_sha !== $head
            && ! $this->isFixing($row)
            && $thread->isOpen()
            && ! $thread->is_legacy
            && $thread->owner_side !== ThreadOwnerSide::Device
            && $thread->queue_paused_reason === null
            && $thread->blocked_reason === null
            && blank($thread->open_questions)
            && ThreadQuestionData::for($thread) === null
            && $thread->headTask()?->targets_external_pr === false;
    }

    /** Whether the branch holds the base branch as the turn last fetched it. GitHub's own answer takes a while. */
    private function containsBase(Thread $thread, ThreadRepository $row): bool
    {
        try {
            return $this->sandboxes->exec($thread, ['bash', '-lc', 'cd ' . escapeshellarg($row->sandbox_path) . ' && git merge-base --is-ancestor ' . escapeshellarg("origin/{$this->baseOf($row)}") . ' HEAD'])->successful();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
