<?php

namespace App\Console\Commands;

use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\DeployDrain;
use App\Services\IncusSandboxManager;
use App\Services\TaskLogger;
use App\Services\Tasks\StopNotifier;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

#[Signature('yak:drain {--wait=300 : Minimum seconds to wait for a silent-but-in-flight task before forcing failure} {--max-wait=2700 : Hard ceiling in seconds — every in-flight task is force-failed once this is reached, regardless of activity} {--poll=5 : Polling interval in seconds}')]
#[Description('Pause new task pickups and wait for in-flight tasks to finish before a container recreate')]
class DrainForDeployCommand extends Command
{
    /**
     * Silence window used to decide whether an in-flight task is still
     * demonstrably alive. Matches yak:reap-orphaned-tasks so the two
     * sweeps agree on what "stalled" means — a long tool call (a full
     * test suite, a docker-compose warmup) can legitimately emit
     * nothing for 10+ minutes (see RunYakJob's class docblock), so a
     * shorter window would force-fail healthy tasks.
     */
    private const SILENCE_MINUTES = 15;

    /** @var list<string> */
    private const AGENT_QUEUES = ['yak-claude', 'yak-one-shots'];

    /**
     * Bounded grace period, after all tasks have settled, for queue
     * workers to finish the agent jobs they hold. A thread's job
     * prepares its turn in a minute or two; one killed half-way is
     * redelivered only `retry_after` seconds later (config/queue.php)
     * and then loses its claim, leaving the turn unwritten. Every job
     * is held meanwhile, so the wait stays short.
     */
    private const WORKER_EXIT_WAIT_SECONDS = 300;

    /**
     * The drain refreshes its flag on every poll, so a drain that dies
     * (a cancelled or timed-out deploy) stops holding jobs within this
     * long. After the drain it covers the recreate until `yak:resume`.
     */
    private const FLAG_SECONDS = 600;

    /**
     * Called by Ansible before a container recreate. Sets the drain
     * cache flag (read by PausesDuringDrain middleware) so queue
     * workers stop picking up new one-shot jobs, then polls for
     * in-flight one-shot tasks to finish. Last, it holds every job and
     * waits for the workers to finish the jobs they hold.
     *
     * Thread tasks are never in flight here: a thread's turn runs on
     * its sandbox runner under `yak-broker`, outside this container,
     * and outlives the recreate. Waiting on one would hold new work for
     * as long as the turn runs, and failing one would stop a live turn.
     *
     * "In-flight" is `Running` **or** `Retrying` — a task set back to
     * Retrying by ProcessCIResultJob is running a full agent session
     * via RetryYakJob and never sets Running again, so a drain that
     * only looked at Running would miss it entirely and report
     * "nothing to drain" while a live retry is destroyed underneath it.
     *
     * The wait is adaptive rather than a fixed budget: a task is only
     * forced to Failed once it has gone quiet (no task_log activity
     * within the silence window) AND at least --wait seconds have
     * elapsed. A task that keeps logging is left alone until --max-wait,
     * a hard ceiling that forces everything regardless of activity.
     *
     * AwaitingCi / AwaitingClarification tasks don't hold a worker and
     * are left alone — they'll resume polling under the new container.
     */
    public function handle(IncusSandboxManager $sandbox): int
    {
        $waitSeconds = (int) $this->option('wait');
        $maxWaitSeconds = (int) $this->option('max-wait');
        $pollSeconds = max(1, (int) $this->option('poll'));

        $this->components->info(
            "Drain flag set — workers will pause new one-shot pickups. Waiting up to {$maxWaitSeconds}s total " .
            "(minimum {$waitSeconds}s patience for a silent task, " . self::SILENCE_MINUTES . ' min silence window).'
        );

        $elapsed = 0;
        while (true) {
            $this->holdJobs(PausesDuringDrain::ONE_SHOTS);

            $inFlight = YakTask::whereIn('status', [TaskStatus::Running, TaskStatus::Retrying])->whereNull('thread_id')->get();

            if ($inFlight->isEmpty()) {
                $this->components->info('No in-flight tasks — drain complete.');

                break;
            }

            $ceilingReached = $elapsed >= $maxWaitSeconds;
            $silenceThreshold = now()->subMinutes(self::SILENCE_MINUTES);

            $remaining = $this->settleStragglers($inFlight, $sandbox, $ceilingReached, $elapsed, $waitSeconds, $maxWaitSeconds, $silenceThreshold);

            if ($remaining->isEmpty()) {
                break;
            }

            $this->reportProgress($remaining, $silenceThreshold, $elapsed, $waitSeconds, $maxWaitSeconds);

            Sleep::for($pollSeconds)->seconds();
            $elapsed += $pollSeconds;
        }

        $this->holdJobs(PausesDuringDrain::ALL);
        $this->waitForStragglerWorkers($pollSeconds);
        $this->holdJobs(PausesDuringDrain::ALL);

        return self::SUCCESS;
    }

    private function holdJobs(string $phase): void
    {
        DeployDrain::markStarted();
        Cache::put(PausesDuringDrain::CACHE_KEY, $phase, now()->addSeconds(self::FLAG_SECONDS));
    }

    /**
     * Force-fail whichever of the in-flight tasks are past the point
     * they're allowed to keep running, returning the ones still owed
     * more patience.
     *
     * @param  Collection<int, YakTask>  $inFlight
     * @return Collection<int, YakTask>
     */
    private function settleStragglers(
        Collection $inFlight,
        IncusSandboxManager $sandbox,
        bool $ceilingReached,
        int $elapsed,
        int $waitSeconds,
        int $maxWaitSeconds,
        CarbonInterface $silenceThreshold,
    ): Collection {
        $remaining = collect();

        foreach ($inFlight as $task) {
            if ($ceilingReached) {
                $this->failStraggler(
                    $task,
                    $sandbox,
                    "Deploy interrupted the task after hitting the {$maxWaitSeconds}s drain ceiling.",
                    ['max_wait_seconds' => $maxWaitSeconds],
                );

                continue;
            }

            $silent = $this->isSilent($task, $silenceThreshold);

            if ($elapsed >= $waitSeconds && $silent) {
                $this->failStraggler(
                    $task,
                    $sandbox,
                    "Deploy interrupted the task after {$waitSeconds}s with no activity.",
                    ['wait_seconds' => $waitSeconds, 'silence_minutes' => self::SILENCE_MINUTES],
                );

                continue;
            }

            $remaining->push($task);
        }

        return $remaining;
    }

    /**
     * @param  Collection<int, YakTask>  $remaining
     */
    private function reportProgress(Collection $remaining, CarbonInterface $silenceThreshold, int $elapsed, int $waitSeconds, int $maxWaitSeconds): void
    {
        $alive = $remaining->filter(fn (YakTask $task) => ! $this->isSilent($task, $silenceThreshold))->count();
        $silent = $remaining->count() - $alive;

        $this->components->info(
            "Waiting on {$remaining->count()} in-flight task(s) — {$alive} actively logging, {$silent} silent. " .
            "({$elapsed}s elapsed, min patience {$waitSeconds}s, hard ceiling {$maxWaitSeconds}s)"
        );
    }

    private function isSilent(YakTask $task, CarbonInterface $silenceThreshold): bool
    {
        $latestLog = $task->logs()->latest('created_at')->first();

        return $latestLog === null || $latestLog->created_at < $silenceThreshold;
    }

    /**
     * Give straggler yak-claude queue workers a bounded chance to
     * finish releasing their reserved job row before returning control
     * to Ansible. This narrows, but cannot close, the race between "a
     * worker just picked up a job" and the container recreate that
     * follows — Change 0's atomic claim makes a redelivered row
     * non-destructive if we run out of patience here.
     */
    private function waitForStragglerWorkers(int $pollSeconds): void
    {
        $elapsed = 0;

        while ($elapsed < self::WORKER_EXIT_WAIT_SECONDS) {
            $this->holdJobs(PausesDuringDrain::ALL);
            $reserved = $this->reservedWorkerCount();

            if ($reserved === 0) {
                return;
            }

            $this->components->info(
                "Waiting for {$reserved} reserved " . 'agent job(s) to release... ' .
                "({$elapsed}s / " . self::WORKER_EXIT_WAIT_SECONDS . 's)'
            );

            Sleep::for($pollSeconds)->seconds();
            $elapsed += $pollSeconds;
        }

        $remaining = $this->reservedWorkerCount();

        if ($remaining > 0) {
            $this->components->warn(
                "{$remaining} reserved " . 'agent job(s) still outstanding after ' .
                self::WORKER_EXIT_WAIT_SECONDS . 's — proceeding with the recreate anyway.'
            );
        }
    }

    /**
     * Counts the jobs workers of this container hold. A worker killed by
     * an earlier recreate leaves its reservation behind for `retry_after`
     * seconds; one taken before the last `yak:resume` is such a leftover.
     */
    private function reservedWorkerCount(): int
    {
        $connection = Queue::connection();
        $resumedAt = Cache::get(ResumeAfterDeployCommand::RESUMED_AT_KEY);

        if (! $connection instanceof RedisQueue || $resumedAt === null) {
            return array_sum(array_map(fn (string $queue): int => Queue::reservedSize($queue), self::AGENT_QUEUES));
        }

        // A reservation's score is its expiry: when the worker took the job plus retry_after.
        $takenSinceResume = (int) $resumedAt + (int) config('queue.connections.redis.retry_after');

        return array_sum(array_map(
            fn (string $queue): int => (int) $connection->getConnection()->zcount("queues:{$queue}:reserved", (string) $takenSinceResume, '+inf'),
            self::AGENT_QUEUES,
        ));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function failStraggler(YakTask $task, IncusSandboxManager $sandbox, string $reason, array $context = []): void
    {
        // yak:resume-interrupted-tasks only resumes a task that was
        // actually running one of the four claiming jobs when interrupted —
        // a Retrying task is mid-CI-retry via RetryYakJob, and a Running
        // task can also be driven by RunFollowUpJob
        // (which stamps claimed_job_class itself at pickup). Any of
        // those needs a human, so the message must not promise otherwise.
        $resumable = $task->status === TaskStatus::Running
            && in_array($task->claimed_job_class, AgentJobDispatcher::claimableJobClasses(), true);

        $reason .= $resumable
            ? ' It will resume automatically once the deploy finishes.'
            : ' It needs a manual retry once the deploy is done.';

        TaskLogger::warning($task, 'Task interrupted by deploy drain', $context + ['resumable' => $resumable]);

        $task->update([
            'status' => TaskStatus::Failed,
            'completed_at' => now(),
            'interrupted_by_deploy_at' => now(),
        ]);

        Repository::markSetupFailedFor($task);

        try {
            $containerName = $sandbox->containerName($task);
            if ($sandbox->containerExists($containerName)) {
                $sandbox->destroy($containerName);
            }
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('Sandbox destroy failed during drain', [
                'task_id' => $task->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($resumable) {
            StopNotifier::notify($task, TaskStop::deployPaused($reason), NotificationType::Retry);
        } else {
            StopNotifier::notify($task, TaskStop::yakSideProblem($reason));
        }
    }
}
