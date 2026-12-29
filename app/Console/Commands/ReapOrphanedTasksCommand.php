<?php

namespace App\Console\Commands;

use App\DataTransferObjects\TaskStop;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\DeployDrain;
use App\Services\IncusSandboxManager;
use App\Services\TaskLogger;
use App\Services\Tasks\StopNotifier;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('yak:reap-orphaned-tasks {--minutes=15 : Silence threshold before a Running or Retrying task is considered orphaned}')]
#[Description('Finalise tasks stuck in Running or Retrying whose queue worker crashed without calling failed()')]
class ReapOrphanedTasksCommand extends Command
{
    /**
     * A worker can die without triggering Laravel's failed() hook —
     * an OOM kill, a container restart, a process-manager stop
     * during deploy, etc. When that happens the task row stays
     * `running` (or `retrying`), the Incus sandbox stays alive, and
     * the existing yak:cleanup-sandboxes sweep (which only touches
     * containers for terminal tasks) doesn't help.
     *
     * This command finds Running or Retrying tasks whose latest
     * task_log is older than the threshold, marks them Failed with a
     * helpful error, destroys the sandbox, and notifies the source
     * channel via the standard failure path.
     *
     * `Running` and `Retrying` are both in scope:
     *   - Retrying is set by ProcessCIResultJob before dispatching
     *     RetryYakJob, which runs a full agent session and never sets
     *     Running again. It is not a brief transitional state — a
     *     worker crash mid-retry leaves the task stuck exactly like a
     *     crash mid-Running would, with no other sweep covering it.
     *   - AwaitingCi has its own yak:timeout-ci command
     *   - AwaitingClarification has its own yak:cleanup-expired-clarifications
     *   - Pending tasks are just queued, not orphaned
     *   - A task whose turn waits on a live question is quiet until the
     *     person answers; the question's own wait limit ends that turn
     *
     * A thread task's turn is stopped too, so the runner is interrupted
     * and the thread is free for its next message.
     */
    public function handle(IncusSandboxManager $sandbox): int
    {
        // A drain holds every job, so silence during an update and for a while after it is held work, not a lost worker.
        if (DeployDrain::isHoldingWork()) {
            $this->components->info('Update in progress or just finished, skipping.');

            return self::SUCCESS;
        }

        $minutes = (int) $this->option('minutes');
        $threshold = now()->subMinutes($minutes);

        $candidates = YakTask::query()
            ->whereIn('status', [TaskStatus::Running, TaskStatus::Retrying])
            ->where('updated_at', '<', $threshold)
            ->get();

        $reaped = 0;
        foreach ($candidates as $task) {
            if (ThreadLiveQuestions::isOpen($task)) {
                continue;
            }

            // Its sandbox is on a server that gives no answer, so nothing can log. LostServers moves the thread on.
            if ($task->thread?->blocked_reason === ThreadBlockReason::ServerUnreachable || $task->thread?->sandboxParent()?->blocked_reason === ThreadBlockReason::ServerUnreachable) {
                continue;
            }

            $latestLog = $task->logs()->latest('created_at')->first();

            if ($latestLog !== null && $latestLog->created_at >= $threshold) {
                // Worker is still producing output — not orphaned.
                continue;
            }

            $lastTurn = $task->runs()->latest('id')->first();

            if ($lastTurn?->wasStoppedByPerson() === true) {
                // No worker died: somebody pressed Stop and nothing came after it.
                $task->update(['status' => TaskStatus::Failed, 'completed_at' => now()]);
                $task->recordStop(TaskStop::byPerson($lastTurn->stoppedBy->name ?? 'A person'));

                continue;
            }

            $claudeRetryAt = $lastTurn?->turn_state === TurnState::Running ? ($lastTurn->claude_wait['retryAt'] ?? null) : null;

            if ($claudeRetryAt !== null && CarbonImmutable::parse($claudeRetryAt)->gte($threshold)) {
                // Silent on purpose: the turn goes on once Claude's API has had time to come back.
                continue;
            }

            $this->reap($task, $sandbox, $minutes, $latestLog->created_at ?? $task->updated_at ?? now());
            $reaped++;
        }

        $this->components->info("Reaped {$reaped} orphaned task(s)");

        return self::SUCCESS;
    }

    private function reap(YakTask $task, IncusSandboxManager $sandbox, int $minutes, CarbonInterface $lastActivityAt): void
    {
        $resumedAt = DeployDrain::resumedAt();
        $wasEndedByRestart = $resumedAt !== null && $lastActivityAt->lt($resumedAt);
        $errorMessage = "Worker crashed mid-run. No activity for {$minutes}+ minutes, so the task was marked failed.";

        TaskLogger::warning($task, 'Task reaped as orphaned', [
            'threshold_minutes' => $minutes,
        ]);

        $task->update([
            'status' => TaskStatus::Failed,
            'completed_at' => now(),
        ]);

        Repository::markSetupFailedFor($task);

        $thread = $task->thread;

        if ($thread !== null) {
            $this->stopThreadTurn($thread, $task);
        } else {
            $this->destroyTaskSandbox($task, $sandbox);
        }

        StopNotifier::notify($task, $wasEndedByRestart ? TaskStop::restartedForUpdate($task->branch_name, $resumedAt) : TaskStop::yakSideProblem($errorMessage));
    }

    /**
     * The thread keeps its sandbox for the next message; only the stuck turn ends.
     */
    private function stopThreadTurn(Thread $thread, YakTask $task): void
    {
        try {
            app(ThreadTurns::class)->stop($thread, keepsRecording: true);
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('Stopping the thread turn failed during reap', [
                'task_id' => $task->id,
                'thread_id' => $thread->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function destroyTaskSandbox(YakTask $task, IncusSandboxManager $sandbox): void
    {
        try {
            $containerName = $sandbox->containerName($task);
            if ($sandbox->containerExists($containerName)) {
                $sandbox->destroy($containerName);
            }
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('Sandbox destroy failed during reap', [
                'task_id' => $task->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
