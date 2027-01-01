<?php

namespace App\Jobs\AfterTurn;

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Exceptions\ClaudeAuthException;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\Concerns\GuardsTerminalTaskStatus;
use App\Jobs\RetirePersonGhTokensJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\StackProgress;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\NothingToDo;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\PullRequests\MergeContinuation;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadDiffCapture;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\TurnFiles;
use App\Services\Threads\TurnResult;
use App\Services\Threads\UnpushedCommits;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\Support\TaskContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * The work after a turn has ended: what a job did after the agent returned,
 * run in the thread's own sandbox through a SandboxShell. The sandbox is woken
 * for the work and paused again once idle. Each subclass supplies the logic
 * of the job whose turn it finishes.
 */
abstract class FinishThreadTurnJob implements ShouldQueue
{
    use GuardsTerminalTaskStatus;
    use Queueable;

    public int $timeout = 1800;

    /** The job releases itself while its sandbox waits for a place, and waiting is never a failure. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public YakTask $task;

    public function __construct(public int $taskRunId)
    {
        $this->onQueue('yak-claude');
    }

    abstract protected function finishTurn(Repository $repository, AgentRunResult $result, SandboxShell $shell, string $container, RunRecorder $recorder): void;

    abstract protected function reportFailure(string $message, ?\Throwable $cause = null): void;

    /**
     * Whether the job still runs when the head task already ended.
     */
    protected function runsOnTerminalTask(): bool
    {
        return false;
    }

    /**
     * Runs in the job's final step, before the recorder closes.
     */
    protected function afterTurn(): void {}

    public function handle(ThreadSandbox $threadSandbox, SandboxManager $sandboxes): void
    {
        $run = TaskRun::query()->with(['task', 'thread'])->find($this->taskRunId);
        $thread = $run?->thread;

        if ($run === null || $run->task === null || $thread === null) {
            if ($run !== null && $thread !== null) {
                $this->collectFiles($thread, $run);
            }

            return;
        }

        // A task that moved to another thread while the turn ran is no longer this turn's to finish.
        if ($run->task->thread_id !== null && $run->task->thread_id !== $thread->id) {
            $this->markSaved($run);
            $this->collectFiles($thread, $run);

            return;
        }

        $this->task = $run->task;
        TaskContext::set($this->task);
        $recorder = RunRecorder::forTurn($run);
        $isReleased = false;
        $movesToUnknownRepository = false;
        $lostChanges = LostServers::lostChangesSentence($run);
        $servers = app(SandboxServers::class);
        $secondTry = "finish:{$run->id}";

        // The idle sweep would otherwise freeze the sandbox under this job's push.
        $threadSandbox->holdAwake($thread, $this->timeout);

        try {
            if ($this->isStartedAgain($run)) {
                return;
            }

            $this->reopenTaskOfRerun($run, $thread);

            $result = TurnResult::toAgentRunResult($run);
            $recorder->recordOutcome($result);

            if ($this->taskIsTerminal($this->task) && ! $this->runsOnTerminalTask()) {
                return;
            }

            // The new sandbox has nothing of this turn, so the turn would look like one that changed nothing.
            if ($lostChanges !== null) {
                $this->failForLostChanges($recorder, $lostChanges);

                return;
            }

            $repository = Repository::where('slug', $this->task->repo)->first();

            if ($repository === null) {
                $failure = new \RuntimeException("Repository '{$this->task->repo}' not found or not configured in Yak.");
                $recorder->failed($failure);
                $this->reportFailure($failure->getMessage());

                return;
            }

            // A turn that waited for the thread (or a sandbox) leaves its task pending; the turn has run,
            // so the task is running before any step moves it on to CI.
            if ($this->task->status === TaskStatus::Pending) {
                $this->task->update(['status' => TaskStatus::Running]);
            }

            // A destroyed or paused sandbox is woken for the work; when it cannot be, the job waits instead of failing the task.
            if (! $threadSandbox->ensureAwake($thread)->ready) {
                if (! $servers->isReachable($thread->sandboxServer())) {
                    $servers->endSecondTry($secondTry);
                    $servers->endSecondTry(TurnFiles::key($run));
                }

                $this->release(60);
                $isReleased = true;

                return;
            }

            // The wake finds out that the container is gone, and makes a new one.
            if (($lostChanges = LostServers::lostChangesSentence($run)) !== null) {
                $this->failForLostChanges($recorder, $lostChanges);

                return;
            }

            $container = (string) $thread->refresh()->sandbox_container;

            // What follows deletes the sandbox of a sub-thread, and says in the pull request whether there is a recording.
            if (! app(TurnFiles::class)->collect($thread, $run)) {
                $this->release(60);
                $isReleased = true;

                return;
            }

            $this->refreshGitCredentials($sandboxes, $threadSandbox, $thread);
            $this->finishTurn($repository, $result, ThreadShell::for($thread), $container, $recorder);

            $movesToUnknownRepository = $thread->hasRepository() && $this->task->refresh()->repo === Thread::UNKNOWN_REPOSITORY;
        } catch (SandboxServerUnreachable $e) {
            // The work is still in the sandbox, so it is saved when the server is back.
            $servers->endSecondTry($secondTry);
            Log::warning(class_basename($this) . ' waits for a sandbox server', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);
            $this->release(60);
            $isReleased = true;
        } catch (ClaudeAuthException $e) {
            $recorder->failed($e, 'claude_auth');
            $this->reportFailure($e->getMessage());
        } catch (\Throwable $e) {
            if ($servers->deservesSecondTry($thread->sandboxServer(), $secondTry)) {
                report($e);
                $this->release(60);
                $isReleased = true;
            } else {
                Log::error(class_basename($this) . ' failed', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);

                $sentence = SandboxCommandFailed::sentenceFor($e, $thread->sandboxServer());
                $recorder->failed($sentence, class_basename($e));
                $this->reportFailure($sentence, $e);
            }
        } finally {
            // Also a finisher that stopped early leaves files.
            $hasFiles = $isReleased || $lostChanges !== null || $this->collectFiles($thread->refresh(), $run);

            // The sandbox is awake and its tree final here; once paused, the listener's capture would be skipped.
            $this->captureDiff($thread->refresh());

            // The turn may have added or changed .yak/preview.yml, so the cached dev server state is stale.
            app(ThreadPreviewDevServer::class)->forgetState($thread);

            // A started dev server holds any pause until its probe settles, so the first Preview open does not pay cold_start.
            if ($run->refresh()->getAttribute('turn_state') === TurnState::Completed && ! $this->task->answer_only) {
                app(ThreadPreviewDevServer::class)->warmAfterTurn($thread);
            }

            if (! $isReleased && $lostChanges === null && ! $this->task->targets_external_pr && ! $this->task->answer_only && $run->refresh()->getAttribute('turn_state') === TurnState::Completed) {
                $this->pushUnpushedCommits($thread);
            }

            // A released job has saved nothing yet.
            if (! $isReleased) {
                $this->markSaved($run);
            }

            // The sandbox stays awake for a reply; yak:thread-sandboxes pauses it after wake_pause_grace_minutes without activity.
            $threadSandbox->releaseHold($thread);

            $this->afterTurn();

            // The next try still needs the sandbox.
            if (! $isReleased && $hasFiles) {
                $this->removeChildSandbox($run, $thread);
            }

            // A wrong-repository verdict sends the task back to intake: its page continues in a thread that waits for a repository.
            if ($movesToUnknownRepository) {
                try {
                    app(ThreadFactory::class)->moved($thread->refresh(), $this->task, Thread::UNKNOWN_REPOSITORY);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            // A released job has not done its sandbox work yet, so its retry starts the queued turn instead.
            if (! $isReleased) {
                try {
                    app(ConflictFixes::class)->afterTurn($run->refresh());
                } catch (\Throwable $e) {
                    report($e);
                }

                try {
                    app(LiveActivities::class)->turnSettled($run);
                } catch (\Throwable $e) {
                    report($e);
                }

                try {
                    app(QueuedMessageRunner::class)->afterTurn($run->refresh());
                } catch (\Throwable $e) {
                    report($e);
                }

                try {
                    app(ReviewLoop::class)->afterTurn($thread->refresh(), $run->refresh());
                } catch (\Throwable $e) {
                    report($e);
                }

                try {
                    app(WalkthroughTurn::class)->afterTurn($thread->refresh(), $run->refresh());
                } catch (\Throwable $e) {
                    report($e);
                }

                app(StackProgress::class)->check($thread->id);
            }

            $recorder->finish();

            // Last of all, as the close removes the sandbox.
            if (! $isReleased) {
                try {
                    app(NothingToDo::class)->closeAfterTurn($thread->refresh(), $run->refresh());
                } catch (\Throwable $e) {
                    report($e);
                }

                // The pull requests can be merged while the turn ran. After a failed turn a person decides.
                if ($run->turn_state === TurnState::Completed) {
                    try {
                        app(MergeContinuation::class)->start($thread->refresh());
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            }

            TaskContext::clear();
        }
    }

    public function failed(?\Throwable $e): void
    {
        $run = TaskRun::query()->find($this->taskRunId);
        $task = $run?->task;

        if ($run === null || $task === null) {
            return;
        }

        $this->task = $task;

        if (! $this->isStartedAgain($run)) {
            $this->reportFailure($e?->getMessage() ?? 'Job failed without exception');
        }

        // No later attempt saves the changes, so the page stops saying that one will.
        $this->markSaved($run);

        if ($run->thread !== null) {
            $this->pushBeforeRemovingSandbox($run->thread);

            if ($this->collectFiles($run->thread->refresh(), $run)) {
                $this->removeChildSandbox($run, $run->thread);
            }
        }

        // The finisher's own finally block never ran, so the activity ends here.
        try {
            app(LiveActivities::class)->turnSettled($run);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The changes are stored and pushed, or the thread says why not. That covers the turns before this one too, because
     * the sandbox holds all of their work.
     */
    private function markSaved(TaskRun $run): void
    {
        try {
            $marked = TaskRun::query()->where('thread_id', $run->thread_id)->where('id', '<=', $run->id)->whereNotNull('saving_since')->update(['saving_since' => null]);

            if ($marked > 0) {
                ThreadPageRevision::bump((int) $run->thread_id);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Whether the thread already had its next turn after this one failed. The task is that turn's to finish then.
     */
    private function isStartedAgain(TaskRun $run): bool
    {
        return $run->endedInError() && TaskRun::query()->where('thread_id', $run->thread_id)->where('id', '>', $run->id)->exists();
    }

    /**
     * The turn that runs a sub-thread again finishes like a first one, also when its task had already ended without a
     * result: the failed turn before it may write that end at any moment until now.
     */
    private function reopenTaskOfRerun(TaskRun $run, Thread $thread): void
    {
        if (! $thread->isChild()
            || $run->kind !== TaskRunKind::Initial
            || ! in_array($this->task->status, [TaskStatus::Failed, TaskStatus::Expired, TaskStatus::AwaitingClarification], true)
            || ! TaskRun::query()->where('thread_id', $thread->id)->where('id', '<', $run->id)->exists()) {
            return;
        }

        $this->task->update(['status' => TaskStatus::Pending, 'error_log' => null, 'completed_at' => null]);
    }

    /**
     * Whatever finisher ran, commits the turn left on the thread's branch go to the remote, so a later Open PR finds the branch.
     */
    private function pushUnpushedCommits(Thread $thread): void
    {
        app(UnpushedCommits::class)->pushAfterTurn($thread);

        $task = $this->task->fresh();

        // A sub-thread with a pull request of its own may commit after its task ended without one, for example after a message.
        // Commits after a pull request that was merged or closed take it off the task, and need the next one.
        $needsPullRequest = ($thread->isChild() && $thread->opens_pull_request) || ($task?->pr_opened_at !== null && $task->pr_url === null);

        if ($this->task->mode === TaskMode::Research || ($needsPullRequest && $this->taskIsTerminal($task))) {
            app(OpenPullRequest::class)->openAfterTurn($thread->refresh());
        }
    }

    /**
     * A finisher that failed may have stopped before the push: the commits go to the remote now, and when that fails the thread says
     * so and keeps its sandbox.
     */
    private function pushBeforeRemovingSandbox(Thread $thread): void
    {
        if (! $thread->isChild()) {
            return;
        }

        try {
            if (app(ThreadSandbox::class)->ensureAwake($thread->refresh())->ready) {
                app(UnpushedCommits::class)->pushAfterTurn($thread);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function failForLostChanges(RunRecorder $recorder, string $sentence): void
    {
        $recorder->failed(new \RuntimeException($sentence));
        $this->reportFailure($sentence);
    }

    /**
     * The last step of a sub-thread's finisher, also when the finisher fails: the sandbox goes once nothing runs or waits on it.
     */
    private function removeChildSandbox(TaskRun $run, Thread $thread): void
    {
        if (! $thread->isChild()) {
            return;
        }

        try {
            app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($thread->refresh(), $run->refresh(), $this->task);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Copies what the turn left on another server. False when a job has to do it later, so the sandbox must stay. */
    private function collectFiles(Thread $thread, TaskRun $run): bool
    {
        if (app(TurnFiles::class)->collect($thread, $run)) {
            return true;
        }

        rescue(fn () => CollectTurnArtifactsJob::queueFor($thread, $run));

        return false;
    }

    private function captureDiff(Thread $thread): void
    {
        if ($thread->sandbox_state === ThreadSandboxState::Running) {
            app(ThreadDiffCapture::class)->capture($thread);
        }
    }

    /**
     * The credential helper baked into the sandbox may have expired during a
     * long turn, which would surface as a 401 on push.
     */
    private function refreshGitCredentials(SandboxManager $sandboxes, ThreadSandbox $threadSandbox, Thread $thread): void
    {
        if (! $sandboxes instanceof IncusThreadSandboxManager) {
            return;
        }

        $credentials = app(ThreadGitHubCredentials::class);

        // The turn is over, so the rewrite hands gh back to the bot; the person's token ends even when it fails.
        try {
            $this->rewriteGitCredentials($threadSandbox, $thread, $credentials);
        } finally {
            try {
                $credentials->retirePersonTokens($thread);
            } catch (\Throwable $e) {
                rescue(fn () => RetirePersonGhTokensJob::dispatch($thread->id));
                Log::warning('Ending the GitHub user token after the turn failed', ['thread' => $thread->id, 'error' => $e->getMessage()]);
            }
        }
    }

    private function rewriteGitCredentials(ThreadSandbox $threadSandbox, Thread $thread, ThreadGitHubCredentials $credentials): void
    {
        try {
            $credentials->refresh($thread);

            return;
        } catch (\Throwable) {
            // The sandbox may have been paused behind the turn; wake it and try once more.
        }

        try {
            if ($threadSandbox->ensureAwake($thread->refresh())->ready) {
                $credentials->refresh($thread);
            }
        } catch (\Throwable $e) {
            // The token already in the sandbox may still work; the push reports its own failure if it does not.
            Log::warning('Refreshing the sandbox GitHub token failed after the turn', ['thread' => $thread->id, 'error' => $e->getMessage()]);
        }
    }
}
