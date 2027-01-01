<?php

namespace App\Jobs;

use App\Actions\EnqueuePrReview;
use App\Agents\ClaudeCodeOutputParser;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\ClaudeAuthException;
use App\Jobs\Concerns\ClaimsTask;
use App\Jobs\Concerns\HandlesAgentJobFailure;
use App\Jobs\Concerns\NotifiesSourceOfFailure;
use App\Jobs\Concerns\ReturnsTaskToQueue;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\LimitsConcurrentSetups;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Models\DailyCost;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\ConfigPullRequests;
use App\Services\IncusSandboxManager;
use App\Services\Repositories\RepositoryVisibility;
use App\Services\RepositoryConfig;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\TemplateCopyQueue;
use App\Services\TaskLogger;
use App\Services\TaskMetricsAccumulator;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\SetupHistory;
use App\Services\Threads\SetupScriptHash;
use App\Services\YakConfigFiles;
use App\Support\MarkdownText;
use App\Support\TaskContext;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class SetupYakJob implements ShouldBeUnique, ShouldQueue
{
    use ClaimsTask;
    use HandlesAgentJobFailure {
        failed as handleAgentJobFailure;
    }
    use InteractsWithQueue;
    use NotifiesSourceOfFailure;
    use Queueable;
    use ReturnsTaskToQueue;

    // Setup on heavy repos legitimately exceeds an hour: local docker image
    // builds, composer/npm installs, migrations, and verification. Task 5431
    // (Geocodio/geocodio) finished the setup twice and was hard-killed during
    // final wrap-up at exactly 3600s both times.
    public int $timeout = 7200;

    // Seconds reserved between the agent's own deadline and the worker's
    // pcntl hard kill, so the agent can wind down and report a result
    // instead of being SIGKILLed mid-stream.
    private const AGENT_SHUTDOWN_BUFFER_SECONDS = 180;

    // A failed setup rarely succeeds on retry without manual intervention,
    // and each retry burns another agent budget. Fail fast; users can
    // re-trigger via the "Re-run Setup" button, which dispatches a fresh task.
    public int $tries = 1;

    /**
     * Releases from PausesDuringDrain and from a busy Claude account
     * increment the attempt counter, so the worker's --tries=3 would fail a
     * held job after three minutes. This method takes precedence over tries
     * and lets a job wait out a drain or a re-authentication.
     *
     * retryUntil() and $tries=1 only actually collide on the hard-kill path
     * (worker timeout / SIGKILL / OOM): a release from PausesDuringDrain or
     * a busy account never reaches the agent, so it costs nothing but a
     * queue row and isn't a "retry" in the budget-spending sense $tries=1
     * guards against. A hard kill after the agent has already started is a
     * real retry, and with a 3600s+ timeout on this job that path is the
     * likely one, so handle() below fails outright rather than re-running
     * the agent and burning a second budget.
     */
    public function retryUntil(): \DateTimeInterface
    {
        // A setup waits its turn behind LimitsConcurrentSetups for as long as the batch ahead of it takes, and the deadline is fixed when the job is dispatched.
        return now()->addDays(3);
    }

    /**
     * When this job object was built, which is when it went on the queue.
     * Serialised with the job so the run record can measure queue wait.
     */
    public readonly CarbonImmutable $queuedAt;

    public function __construct(
        public YakTask $task,
    ) {
        $this->queuedAt = CarbonImmutable::now();
        $this->onQueue('yak-one-shots');
    }

    /**
     * Dispatch-level dedupe, defence in depth against the atomic claim in
     * ClaimsTaskAtomically. See RunYakJob::uniqueFor() for the reasoning
     * on the 900s window.
     */
    public function uniqueId(): string
    {
        return "task:{$this->task->id}";
    }

    public function uniqueFor(): int
    {
        return 900;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new PausesDuringDrain,
            new LimitsConcurrentSetups,
            new ClaimsTaskAtomically,
        ];
    }

    /**
     * The worker's hard kill (timeout, crash) lands here without ever
     * reaching handleError(), which normally resets setup_status — so the
     * repo would show 'running' forever. Only downgrade when the task
     * actually failed: failed() can also fire after a successful run if a
     * post-success cleanup step blew up, and a promoted template is ready.
     */
    public function failed(?\Throwable $e): void
    {
        $this->handleAgentJobFailure($e);

        if ($this->task->fresh()?->status === TaskStatus::Failed) {
            Repository::where('slug', $this->task->repo)->first()?->update(['setup_status' => 'failed']);
        }
    }

    public function handle(AgentRunner $agent): void
    {
        TaskContext::set($this->task);

        try {
            $this->runSetup($agent);
        } finally {
            TaskContext::clear();
        }
    }

    private function runSetup(AgentRunner $agent): void
    {
        $repository = Repository::where('slug', $this->task->repo)->firstOrFail();

        // See retryUntil()'s docblock: a real retry (attempts() > 1) that
        // already reached the agent on a prior attempt was hard-killed, not
        // released by a free middleware hold. Re-running would burn a
        // second agent budget for a setup that rarely succeeds on retry
        // anyway (the same reasoning behind $tries=1). Fail outright instead.
        if ($this->attempts() > 1 && $this->agentAlreadyRanOnPreviousAttempt()) {
            $this->handleError(
                $repository,
                'Setup was hard-killed (timeout, crash, or OOM) after the agent had already started on a previous attempt. Not retrying automatically to avoid burning another agent budget — use "Re-run Setup" to try again.',
            );

            return;
        }

        // Normally already claimed by the ClaimsTaskAtomically middleware
        // before this method ran; claimTask() is idempotent per instance,
        // so this is the actual claim only when handle() is called
        // directly (as in tests), bypassing the middleware pipeline.
        if (! $this->claimTask()) {
            return;
        }

        // Asked before the old template goes: the repository keeps it while the setup waits.
        if (! rescue(fn (): bool => app(SandboxPlacement::class)->placeSetup($this->task), false)) {
            $this->returnToQueue(30);

            return;
        }

        $sandbox = app(IncusSandboxManager::class);
        $containerName = null;
        $hasNoAccountSlot = false;
        $recorder = RunRecorder::start($this->task, TaskRunKind::Setup, self::class, $this->task->dispatched_at ?? $this->queuedAt, 'yak-one-shots');

        TaskLogger::info($this->task, 'Picked up by worker — setup');
        $repository->update(['setup_status' => 'running']);

        try {
            // Always build setup sandboxes from the empty yak-base, not
            // from any existing repo template. Without this, a re-run of
            // Setup clones from the previously-promoted template whose
            // /workspace is already populated, and `git clone` fails with
            // "destination path already exists and is not empty". A repository
            // with no stored snapshot can still have a leftover template (for
            // example after it was removed and added again), so that is deleted too.
            if (! empty($repository->sandbox_snapshot)) {
                $sandbox->invalidateTemplate($repository);
                $repository->refresh();
            } else {
                $sandbox->destroyTemplate($repository);
            }

            // A repo whose visibility is unknown counts as public, so GitHub is asked first: a private repo must not lose its credentials to a slow sync.
            if ($repository->github_visibility === null && app(RepositoryVisibility::class)->refresh($repository) !== null) {
                $repository->refresh();
            }

            $isLimited = $repository->isPublicOnGitHub();
            $containerName = $sandbox->create($this->task, $repository, $isLimited);
            $recorder->mark('sandbox_create');
            TaskLogger::info($this->task, 'Sandbox created', ['container' => $containerName]);

            // Clone the repo inside the sandbox
            $this->cloneRepoInSandbox($sandbox, $containerName, $repository);

            // Checkout default branch
            $workspacePath = IncusSandboxManager::workspacePath();
            $sandbox->run($containerName, "cd {$workspacePath} && git checkout {$repository->default_branch}", timeout: 30);
            $recorder->mark('git_prepare');

            TaskLogger::info($this->task, 'Starting Claude agent');

            $request = new AgentRunRequest(
                prompt: YakPromptBuilder::setupPrompt($repository->name, $repository->settings()->previewManifest(), app(SetupHistory::class)->before($repository, $this->task)),
                systemPrompt: YakPromptBuilder::systemPrompt($this->task),
                containerName: $containerName,
                timeoutSeconds: $this->agentTimeoutSeconds(),
                maxBudgetUsd: (float) config('yak.max_budget_per_task'),
                maxTurns: (int) config('yak.max_turns'),
                model: (string) config('yak.default_model'),
                resumeSessionId: null,
                mcpConfigPath: $isLimited ? null : config('yak.mcp_config_path'),
                task: $this->task,
            );

            $recorder->agentStarted($request);
            $result = $agent->run($request);
            $recorder->agentFinished($result);

            if ($result->isError) {
                TaskMetricsAccumulator::record($this->task, $result);
                $this->handleError(
                    $repository,
                    $result->failureMessage(),
                    $result->classifiedStop,
                );

                return;
            }

            $setupFailure = ClaudeCodeOutputParser::extractSetupFailure($result->resultSummary);

            if ($setupFailure !== null) {
                TaskMetricsAccumulator::record($this->task, $result);
                $this->handleError($repository, "Setup could not finish: {$setupFailure}");

                return;
            }

            $this->handleSuccess($repository, $result, $sandbox, $containerName, $isLimited);
            $recorder->mark('post_agent');
        } catch (AccountSlotUnavailable) {
            // Every turn slot of the account is taken: the task goes back to the queue once its sandbox is gone.
            $hasNoAccountSlot = true;
            TaskLog::query()->where('yak_task_id', $this->task->id)->where('message', 'Starting Claude agent')->delete();
        } catch (ClaudeAuthException $e) {
            Log::error('SetupYakJob auth failure', [
                'task_id' => $this->task->id,
                'error' => $e->getMessage(),
            ]);

            $recorder->failed($e, 'claude_auth');
            $this->handleError($repository, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('SetupYakJob failed', [
                'task_id' => $this->task->id,
                'error' => $e->getMessage(),
            ]);

            $recorder->failed($e);
            $this->handleError($repository, $e->getMessage());
        } finally {
            $recorder->closePostAgent();

            try {
                // Always clean up the sandbox on setup (we snapshot first on success)
                if ($containerName !== null) {
                    $sandbox->destroy($containerName);
                    $recorder->mark('teardown');
                }
            } finally {
                $recorder->finish();

                if ($hasNoAccountSlot) {
                    $this->returnToQueue(30);
                }
            }
        }
    }

    /**
     * Agent budget = job timeout minus time already spent (template
     * invalidation, sandbox create, clone) minus a shutdown buffer.
     * A fixed "$timeout - 30" ignored the pre-agent work, so the agent's
     * graceful deadline landed at the same instant as the worker's pcntl
     * hard kill — and the hard kill won, discarding the whole run.
     */
    private function agentTimeoutSeconds(): int
    {
        $startedAt = $this->task->started_at ?? now();
        $elapsed = (int) $startedAt->diffInSeconds(now());

        return max(60, $this->timeout - $elapsed - self::AGENT_SHUTDOWN_BUFFER_SECONDS);
    }

    private function cloneRepoInSandbox(IncusSandboxManager $sandbox, string $containerName, Repository $repository): void
    {
        if (empty($repository->git_url)) {
            throw new \RuntimeException("Repository {$repository->slug} has no git_url configured.");
        }

        $workspacePath = IncusSandboxManager::workspacePath();

        TaskLogger::info($this->task, "Cloning {$repository->git_url} in sandbox");

        // Configure git identity + credentials inside the sandbox.
        $sandbox->configureGitIdentity($containerName);
        $sandbox->injectGitCredentials($containerName, $repository, needsWrite: false);

        $result = $sandbox->run(
            $containerName,
            "git clone {$repository->git_url} {$workspacePath}",
            timeout: 120,
        );

        if ($result->exitCode() !== 0) {
            throw new \RuntimeException("Failed to clone repository in sandbox: {$result->errorOutput()}");
        }
    }

    private function handleSuccess(Repository $repository, AgentRunResult $result, IncusSandboxManager $sandbox, string $containerName, bool $isLimited): void
    {
        TaskMetricsAccumulator::record($this->task, $result);

        // Capture the preview_manifest if the agent emitted one.
        $manifest = ClaudeCodeOutputParser::extractPreviewManifest($result->resultSummary);
        if ($manifest !== null) {
            $repository->preview_manifest = $manifest;
            $repository->save();
        }

        // Promote the setup container to a repo template with snapshot.
        // Future tasks for this repo will clone from this snapshot (instant CoW).
        // This also bumps current_template_version to 1+ so DeployBranchJob can proceed.
        $this->runSetupScript($repository, $sandbox, $containerName, $isLimited);
        $setupScriptHash = app(SetupScriptHash::class)->forSandbox($containerName);
        $previewManifestHash = app(SetupScriptHash::class)->forSandbox($containerName, SetupScriptHash::PREVIEW_MANIFEST_PATH);
        $snapshotRef = $sandbox->promoteToTemplate($containerName, $repository);

        $this->task->update([
            'status' => TaskStatus::Success,
            'result_summary' => $result->resultSummary,
            'model_used' => config('yak.default_model'),
            'completed_at' => now(),
        ]);

        DailyCost::accumulate($result->costUsd);

        TaskLogger::info($this->task, 'Task completed');
        $repository->update([
            'setup_status' => 'ready',
            'sandbox_snapshot' => $snapshotRef,
            'sandbox_built_limited' => $isLimited,
            'setup_script_hash' => $setupScriptHash,
            'preview_manifest_hash' => $previewManifestHash,
            'test_command' => ClaudeCodeOutputParser::extractTestCommand($result->resultSummary) ?? $repository->test_command,
        ]);

        // Only now does the template of a public repository count as up to date.
        rescue(fn () => app(TemplateCopyQueue::class)->copiesEverywhere());

        app(EnqueuePrReview::class)->releaseHeld($repository);

        // The config PR opens only once the repository is ready, so the review
        // its webhook queues finds a sandbox snapshot to run against.
        if ($manifest !== null) {
            $this->openConfigPullRequest($repository, $manifest);
        }

        SendNotificationJob::dispatch($this->task, NotificationType::Result, "Repository {$repository->name} is set up. I can work on tasks there now.");
    }

    /**
     * Runs the repository's `.yak/setup.sh` in the template sandbox so the
     * promoted template carries what the script installs. Build credentials
     * reach it through the exec environment only, and never in a limited sandbox:
     * the template of a public repo is copied by every limited thread. A failing script throws, which
     * fails the setup before the sandbox is promoted.
     */
    private function runSetupScript(Repository $repository, IncusSandboxManager $sandbox, string $containerName, bool $isLimited): void
    {
        $workspacePath = IncusSandboxManager::workspacePath();

        if ($sandbox->run($containerName, "[ -f {$workspacePath}/.yak/setup.sh ]", timeout: 30)->exitCode() !== 0) {
            return;
        }

        $configured = array_map('strval', $repository->build_credentials ?? []);
        $credentials = $isLimited ? [] : $configured;
        $result = $sandbox->run($containerName, "cd {$workspacePath} && bash .yak/setup.sh", timeout: 900, env: $credentials);

        if ($result->failed()) {
            $output = trim($result->output() . "\n" . $result->errorOutput());

            foreach ($credentials as $credential) {
                if ($credential !== '') {
                    $output = str_replace($credential, '[redacted]', $output);
                }
            }

            $output = (string) preg_replace('#(://)[^/@\s]+@#', '$1[redacted]@', $output);

            $hint = $isLimited && $configured !== [] ? ' Build credentials are not used for public repos.' : '';

            throw new \RuntimeException(".yak/setup.sh failed (exit {$result->exitCode()}):{$hint} " . mb_strcut($output, 0, 4000));
        }
    }

    /**
     * Opens the PR that adds `.yak/config.yml` and `.yak/preview.yml`, only
     * when GitHub was read cleanly and neither file exists, so an unreadable
     * state never produces a PR that could overwrite real files. The database
     * manifest stays the fallback, so a failure here never fails setup.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function openConfigPullRequest(Repository $repository, array $manifest): void
    {
        try {
            // The page may have left the CI system blank, and FinishAddingRepositoryJob corrects it while setup runs.
            $repository->refresh();
            $snapshot = app(RepositoryConfig::class)->snapshot($repository);

            if ($snapshot->state !== 'read' || isset($snapshot->files['config.yml']) || isset($snapshot->files['preview.yml'])) {
                return;
            }

            $files = app(YakConfigFiles::class)->forSetup($repository, $manifest);
            $commands = collect(['cold_start', 'checkout_refresh'])->contains(fn (string $key): bool => filled($manifest[$key] ?? null));
            $previewSummary = (isset($manifest['port']) ? 'Port ' . (int) $manifest['port'] . ', ' : '')
                . 'health probe ' . MarkdownText::code((string) ($manifest['health_probe_path'] ?? '/'))
                . ($commands ? ', start and refresh commands' : '');
            $body = view('pull-requests.setup-config', ['previewSummary' => $previewSummary])->render();

            $pullRequest = app(ConfigPullRequests::class)->open(
                $repository, 'yak/setup-config', $files, "Add Yak config for {$repository->name}", $body, 'Add Yak config',
            );

            TaskLogger::info($this->task, 'Opened .yak/ setup PR', ['url' => $pullRequest['url']]);
        } catch (\Throwable $e) {
            TaskLogger::warning($this->task, 'Could not open the .yak/ setup PR: ' . $e->getMessage());
        }
    }

    /**
     * Whether a previous attempt at this task got far enough to spend
     * agent budget. `TaskLog` rows are stamped with the attempt they were
     * logged under (see TaskLogger::log()), and 'Starting Claude agent' is
     * logged immediately before `$agent->run()` -- the point past which a
     * hard kill discards real work rather than an idle queue wait. Only
     * a row since this job was queued counts: a retry by a person is a new job.
     */
    private function agentAlreadyRanOnPreviousAttempt(): bool
    {
        return TaskLog::query()
            ->where('yak_task_id', $this->task->id)
            ->where('message', 'Starting Claude agent')
            ->where('created_at', '>=', $this->queuedAt->startOfSecond())
            ->exists();
    }

    /** A classified stop (such as the account's usage limit and its reset time) is kept for the threads that wait on this setup. */
    private function handleError(Repository $repository, string $errorMessage, ?TaskStop $stop = null): void
    {
        // Don't overwrite a task that's already terminal — see
        // RunYakJob::handleError() for the full reasoning. The repository
        // still needs its setup_status cleared either way, or a later
        // Setup dispatch would find it wedged at "running".
        if ($this->taskIsTerminal($this->task->fresh())) {
            $repository->update(['setup_status' => 'failed']);

            return;
        }

        $this->task->update([
            'status' => TaskStatus::Failed,
            'error_log' => $errorMessage,
            'completed_at' => now(),
        ]);

        TaskLogger::log($this->task, 'Task failed', TaskStop::failureLogLevel($stop), ['error' => $errorMessage]);
        $repository->update(['setup_status' => 'failed']);

        $this->notifySourceOfFailure($errorMessage, $stop);
    }
}
