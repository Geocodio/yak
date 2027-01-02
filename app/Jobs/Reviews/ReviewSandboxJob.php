<?php

namespace App\Jobs\Reviews;

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\SandboxReference;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\ReviewCopyRefused;
use App\Jobs\Concerns\ClaimsTask;
use App\Jobs\Concerns\GuardsTerminalTaskStatus;
use App\Jobs\Concerns\ReturnsTaskToQueue;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Middleware\WaitsForReviewPlace;
use App\Models\DailyCost;
use App\Models\Repository;
use App\Models\ReviewBuild;
use App\Models\ReviewCopy;
use App\Models\YakTask;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\PreviewManifestResolver;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewPullRequest;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\TaskLogger;
use App\Services\TaskMetricsAccumulator;
use App\Services\Telemetry\RunRecorder;
use App\Support\SecretRedactor;
use App\Support\TaskContext;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Work of Claude on a pull request in a sandbox of its own, with the app of the branch running. It takes one of the places
 * of the reviews. Nothing leaves the sandbox except what the job reads, and nothing is written to GitHub.
 */
abstract class ReviewSandboxJob implements ShouldBeUnique, ShouldQueue
{
    use ClaimsTask;
    use GuardsTerminalTaskStatus;
    use InteractsWithQueue;
    use Queueable;
    use ReturnsTaskToQueue;

    public int $timeout = 3600;

    /** The time that stays for the work after Claude, so a slow plan still gets checked. */
    private const int AFTER_AGENT_SECONDS = 1200;

    /** The time that stays to remove the sandbox. A worker that stops this job would leave it behind. */
    protected const int CLEANUP_SECONDS = 120;

    public readonly CarbonImmutable $queuedAt;

    protected string $container = '';

    private string $server = '';

    /** The saved build that the code of the branch started from. */
    private ?ReviewBuild $build = null;

    private int $startedAt = 0;

    public function __construct(public YakTask $task)
    {
        $this->queuedAt = CarbonImmutable::now();
        $this->onQueue('yak-one-shots');
    }

    public function uniqueId(): string
    {
        return "task:{$this->task->id}";
    }

    public function uniqueFor(): int
    {
        return 900;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new PausesDuringDrain, new WaitsForReviewPlace, new ClaimsTaskAtomically, new EnsureRepoReady];
    }

    /** The work with the sandbox. It returns one line about the result. */
    abstract protected function work(AgentRunner $agent, RunRecorder $recorder, Repository $repository): string;

    /** The task failed for good. */
    abstract protected function ended(string $error): void;

    public function handle(AgentRunner $agent): void
    {
        TaskContext::set($this->task);

        try {
            $this->runTask($agent);
        } finally {
            TaskContext::clear();
        }
    }

    public function failed(?Throwable $exception): void
    {
        if (! $this->taskClaimLost && ! ($this->taskClaimed && $this->task->isTakenOver())) {
            $this->markFailed($exception?->getMessage() ?? 'The work was interrupted.');
        }
    }

    private function runTask(AgentRunner $agent): void
    {
        $repository = Repository::query()->withoutVisibilityScope()->where('slug', $this->task->repo)->first();

        if ($repository === null) {
            $this->markFailed('This repository is gone.');

            return;
        }

        if (! $this->claimTask()) {
            return;
        }

        $server = rescue(fn (): ?string => app(SandboxPlacement::class)->placeReview($this->task, $repository));

        if ($server === null) {
            $this->returnToQueue(30);

            return;
        }

        if ($server === SandboxReference::LOCAL && $this->waitsForBuild($repository)) {
            $this->returnToQueue(30);

            return;
        }

        $this->server = $server;
        $this->startedAt = now()->getTimestamp();
        $mustWait = false;
        $recorder = RunRecorder::start($this->task, TaskRunKind::Review, static::class, $this->task->dispatched_at ?? $this->queuedAt, 'yak-one-shots');

        try {
            // The author can have lost their access, or the pull request can be closed, since the work was asked for.
            app(ReviewPullRequest::class)->read($repository, (int) $this->context()['pr_number']);
            $summary = $this->work($agent, $recorder, $repository);
            $recorder->mark('post_agent');

            if (! $this->taskIsTerminal($this->task->fresh())) {
                $this->task->update(['status' => TaskStatus::Success, 'completed_at' => now(), 'result_summary' => $summary, 'model_used' => config('yak.default_model')]);
            }
        } catch (AccountSlotUnavailable) {
            $mustWait = true;
        } catch (Throwable $exception) {
            // A pull request that closed while the work waited is no fault, and a warning goes to Sentry.
            $isRefused = $exception instanceof ReviewCopyRefused;
            Log::channel('yak')->log($isRefused ? 'info' : 'warning', 'Work on a pull request failed', ['task_id' => $this->task->id, 'job' => static::class, 'error' => SecretRedactor::redact($exception->getMessage())]);
            $recorder->failed($exception);
            $this->markFailed($exception->getMessage(), $isRefused ? 'info' : 'error');
        } finally {
            $recorder->closePostAgent();

            if ($this->container !== '') {
                rescue(fn () => app(IncusSandboxManager::class)->destroy($this->container));
            }

            $recorder->finish();

            if ($mustWait) {
                $this->returnToQueue(30);
            }
        }
    }

    /**
     * A new sandbox with the code of one commit and its app running. A second call replaces the first sandbox, so the
     * code of the base branch starts from the same data as the branch did.
     *
     * @return array{url: string|null, error: string|null} no url when the repository has no recipe or the app did not start
     */
    protected function openSandbox(Repository $repository, string $commit): array
    {
        $sandbox = app(IncusSandboxManager::class);
        $number = (int) $this->context()['pr_number'];
        $manifestData = $this->recipe($repository, $commit);
        // Saved builds are on the main server only.
        $hasBuilds = $this->server === SandboxReference::LOCAL && ReviewBuilds::saves($repository, $manifestData);
        $build = match (true) {
            ! $hasBuilds => null,
            $this->container === '' => $this->build = app(ReviewBuilds::class)->findReady($repository, $number, $commit, $manifestData),
            default => app(ReviewBuilds::class)->comparableTo($this->build, $repository, $number, $commit, $manifestData),
        };
        // The nightly build of an earlier commit does not have this commit yet.
        $isBuilt = $build?->current_commit_sha === $commit;
        $this->container = $sandbox->create($this->task, $repository, $repository->isPublicOnGitHub(), $this->server, $build?->container_name);
        $sandbox->injectGitCredentials($this->container, $repository, needsWrite: false);

        $manifest = $manifestData === [] ? null : PreviewManifest::fromArray($manifestData);
        $error = null;

        if ($manifest !== null && $manifest->coldStart !== '') {
            $error = $this->tryCommand($manifest->coldStart, $manifest->coldStartTimeoutSeconds, 'The app did not start');
            // The containers of a compose app write files in the workspace as root, and git cannot replace those.
            $sandbox->run($this->container, DeploymentContainerManager::reclaimWorkspaceCommand(IncusSandboxManager::workspacePath()), timeout: $this->atMost($manifest->checkoutRefreshTimeoutSeconds), asRoot: true)->throw();
        }

        foreach ([$this->context()['base_sha'], "pull/{$number}/head"] as $reference) {
            $this->inWorkspace('git fetch origin ' . escapeshellarg((string) $reference), 120)->throw();
        }

        $this->inWorkspace('git checkout --force ' . escapeshellarg($commit), 60)->throw();

        if ($manifest === null) {
            return ['url' => null, 'error' => null];
        }

        $refresh = $sandbox->fileExists($this->container, IncusSandboxManager::workspacePath() . '/.yak/preview.sh') ? './.yak/preview.sh ' . escapeshellarg($commit) : $manifest->checkoutRefresh;

        // A saved build holds no dataset, so what the commands put there is not in the clone.
        if ($error === null && (! $isBuilt || $repository->hasDatasetVersion()) && $refresh !== '') {
            $error = $this->tryCommand('cd ' . IncusSandboxManager::workspacePath() . " && {$refresh}", $manifest->checkoutRefreshTimeoutSeconds, 'The app could not be updated to this commit');
        }

        $url = 'http://localhost:' . $manifest->defaultPort();
        $probe = 'for i in $(seq 1 ' . max(5, $manifest->healthProbeTimeoutSeconds) . '); do curl -fsS -m 3 -o /dev/null ' . escapeshellarg($url . $manifest->healthProbePath) . ' && exit 0; sleep 1; done; exit 1';
        $error ??= $this->tryCommand($probe, $manifest->healthProbeTimeoutSeconds * 4 + 30, "The app did not answer at {$manifest->healthProbePath}");

        return ['url' => $error === null ? $url : null, 'error' => $error];
    }

    /** The commit is built once: for the copies of the reviewers and for this work. */
    private function waitsForBuild(Repository $repository): bool
    {
        $commit = (string) ($this->context()['head_sha'] ?? '');

        return $commit !== '' && rescue(fn (): bool => app(ReviewBuilds::class)->isWorthWaiting($repository, (int) $this->context()['pr_number'], $commit, $this->recipe($repository, $commit)), false);
    }

    /**
     * @return array<string, mixed>
     */
    private function recipe(Repository $repository, string $commit): array
    {
        return app(PreviewManifestResolver::class)->manifestFor(new ReviewCopy(['repository_id' => $repository->id, 'pr_number' => (int) $this->context()['pr_number']]), $commit);
    }

    protected function runAgent(AgentRunner $agent, RunRecorder $recorder, string $prompt): AgentRunResult
    {
        $request = new AgentRunRequest(
            prompt: $prompt,
            systemPrompt: YakPromptBuilder::systemPrompt($this->task),
            containerName: $this->container,
            timeoutSeconds: max(300, $this->secondsLeft() - self::AFTER_AGENT_SECONDS),
            maxBudgetUsd: (float) config('yak.max_budget_per_task'),
            maxTurns: (int) config('yak.max_turns'),
            model: (string) config('yak.default_model'),
            task: $this->task,
        );

        $recorder->agentStarted($request);
        $result = $agent->run($request);
        $recorder->agentFinished($result);
        TaskMetricsAccumulator::record($this->task, $result);

        if ($result->isError) {
            throw new RuntimeException($result->resultSummary ?: 'Claude stopped with an error.');
        }

        DailyCost::accumulate($result->costUsd);

        if ($this->taskIsTerminal($this->task->fresh())) {
            throw new RuntimeException('The work was stopped.');
        }

        return $result;
    }

    /** Before the worker stops this job. */
    protected function secondsLeft(): int
    {
        return $this->timeout - (now()->getTimestamp() - $this->startedAt);
    }

    /** The time a command may take, so that no command runs on until the worker stops this job. */
    private function atMost(int $seconds): int
    {
        $left = $this->secondsLeft() - self::CLEANUP_SECONDS;

        return $left > 0 ? min($seconds, $left) : throw new RuntimeException('The time for this work is over.');
    }

    protected function inWorkspace(string $command, int $timeoutSeconds): ProcessResult
    {
        return app(IncusSandboxManager::class)->run($this->container, 'cd ' . IncusSandboxManager::workspacePath() . " && {$command}", timeout: $this->atMost($timeoutSeconds));
    }

    /**
     * @return array<string, mixed>
     */
    protected function context(): array
    {
        return (array) json_decode((string) $this->task->context, true);
    }

    private function tryCommand(string $command, int $timeoutSeconds, string $whatFailed): ?string
    {
        $timeoutSeconds = $this->atMost($timeoutSeconds);

        try {
            $result = app(IncusSandboxManager::class)->run($this->container, $command, timeout: $timeoutSeconds);
            // Redacted before it is cut: half a secret looks like no secret.
            $reason = $result->successful() ? null : SecretRedactor::redact(trim($result->errorOutput()) ?: trim($result->output()));
        } catch (ProcessTimedOutException) {
            $reason = "it took longer than {$timeoutSeconds} seconds";
        }

        return $reason === null ? null : $whatFailed . ': ' . Str::limit($reason === '' ? 'no reason given' : mb_substr($reason, -800), 800);
    }

    private function markFailed(string $error, string $level = 'error'): void
    {
        $error = SecretRedactor::redact($error);
        $task = $this->task->fresh();

        if ($task !== null && ! $this->taskIsTerminal($task)) {
            $this->task->update(['status' => TaskStatus::Failed, 'error_log' => $error, 'completed_at' => now()]);
            TaskLogger::log($this->task, 'The work on the pull request failed', $level, ['error' => $error]);
        }

        $this->ended($error);
    }
}
