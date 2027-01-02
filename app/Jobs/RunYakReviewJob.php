<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\Linear\IdentifierExtractor as LinearIdentifierExtractor;
use App\Channels\Linear\IssueFetcher as LinearIssueFetcher;
use App\Channels\Linear\LinearIssueClient;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\ParsedPriorFinding;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\PlacedReviewComments;
use App\DataTransferObjects\ReviewFinding;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TaskStop;
use App\Enums\ClaudeAccountWork;
use App\Enums\ReviewFailureKind;
use App\Enums\ReviewSkipCode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\ClaudeAuthException;
use App\Exceptions\DeepReviewHeld;
use App\Exceptions\PullRequestReviewRejected;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\SandboxServerUnreachable;
use App\Facades\Telemetry;
use App\Jobs\Concerns\ClaimsTask;
use App\Jobs\Concerns\GuardsTerminalTaskStatus;
use App\Jobs\Concerns\NotifiesSourceOfFailure;
use App\Jobs\Concerns\ReturnsTaskToQueue;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Middleware\WaitsForReviewPlace;
use App\Models\DailyCost;
use App\Models\LinearOauthConnection;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\DeepReview\DeepReviewPlanner;
use App\Services\DeepReview\DeepReviewRunner;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\DeepReview\FirstReviewStatus;
use App\Services\DeepReview\ReviewCheck;
use App\Services\DeepReview\StaleDeepReviews;
use App\Services\IncusSandboxManager;
use App\Services\Linear\LinearTickets;
use App\Services\PriorFindingsHydrator;
use App\Services\PriorFindingsRollup;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\ReviewApprovalPolicy;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewBodyParts;
use App\Services\ReviewGraphics\ReviewItem;
use App\Services\ReviewOutputParser;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Sandboxes\RunnerFault;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\TaskLogger;
use App\Services\TaskMetricsAccumulator;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Support\GitHubDiffLines;
use App\Support\Numstat;
use App\Support\PathMatcher;
use App\Support\ReviewLineComments;
use App\Support\ReviewSuggestion;
use App\Support\ReviewWording;
use App\Support\TaskContext;
use App\Support\TaskPageUrl;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RunYakReviewJob implements ShouldBeUnique, ShouldQueue
{
    use ClaimsTask;
    use GuardsTerminalTaskStatus;
    use InteractsWithQueue;
    use NotifiesSourceOfFailure;
    use Queueable;
    use ReturnsTaskToQueue;

    public int $timeout = 3600;

    private const AGENT_SHUTDOWN_BUFFER_SECONDS = 180;

    /** @var array<int, int> */
    public array $backoff = [1, 5, 10];

    /** The visibility answer of this run, asked once before the sandbox is created and used by everything that follows. */
    private ?bool $sandboxIsLimited = null;

    /** A run that has no answer yet asks the repository and so counts an unknown visibility as limited. */
    private function isLimited(): bool
    {
        return $this->sandboxIsLimited ??= Repository::query()->where('slug', $this->task->repo)->first()?->isPublicOnGitHub() ?? true;
    }

    /**
     * Size of the reviewed diff, filled when the deep review is available.
     *
     * @var array{lines_added: int, lines_removed: int, files_changed: int, code_lines: int}
     */
    private array $diffStats = ['lines_added' => 0, 'lines_removed' => 0, 'files_changed' => 0, 'code_lines' => 0];

    /**
     * The findings of the first review as it was posted, after the path excludes.
     *
     * @var array<int, ReviewFinding>
     */
    private array $postedFindings = [];

    /** Set when the failure is known before the error reaches handleError(). */
    private ?ReviewFailureKind $failureKind = null;

    /**
     * Releases from PausesDuringDrain and from a busy Claude account
     * increment the attempt counter, so the worker's --tries=3 would fail a
     * held job after three minutes. This method takes precedence over tries
     * and lets a job wait out a drain or a re-authentication. A day also covers
     * a deep review that waits while a burst of others runs on its account, a
     * few at a time and up to an hour each.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    /**
     * When this job object was built, which is when it went on the queue.
     * Serialised with the job so the run record can measure queue wait.
     */
    public readonly CarbonImmutable $queuedAt;

    public function __construct(public YakTask $task)
    {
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
            new WaitsForReviewPlace,
            new ClaimsTaskAtomically,
            new EnsureRepoReady,
        ];
    }

    public function handle(AgentRunner $agent): void
    {
        TaskContext::set($this->task);

        try {
            $this->runTask($agent);
        } finally {
            TaskContext::clear();
            rescue(fn () => app(ReviewLoop::class)->reviewEnded($this->task->refresh()));
            rescue(fn () => $this->pickCases());
        }
    }

    /** A reviewer finds the cases ready, so Yak picks them as soon as its own review is there. */
    private function pickCases(): void
    {
        $repository = $this->task->status === TaskStatus::Success ? Repository::query()->withoutVisibilityScope()->where('slug', $this->task->repo)->first() : null;
        $number = $this->task->pullRequestNumber();

        if ($repository !== null && $number !== null) {
            app(ReviewCasePicking::class)->request($repository, $number);
        }
    }

    /**
     * Called when the job fails for good, a timeout included: the review check must not stay running.
     */
    public function failed(\Throwable $exception): void
    {
        // A newer job took over the task, for example when a person resumed a held deep review.
        if (isset($this->job, $this->task->queue_job_uuid) && $this->job->uuid() !== $this->task->queue_job_uuid) {
            return;
        }

        // Any other error can reach a task that was queued again meanwhile. The claim succeeds only for a task that
        // waits: one that runs can belong to another copy of this job.
        if ($exception instanceof MaxAttemptsExceededException && $this->claimTask()) {
            $this->handleError('The check waited too long for its turn and was stopped. Run it again.');
        }

        app(ReviewCheck::class)->failed($this->task);
        $this->failUnfinishedDeepReview();
        rescue(fn () => app(ReviewLoop::class)->reviewEnded($this->task->refresh()));
    }

    /**
     * A plain review whose deep run died without its own failure handling is marked failed, so the first
     * review says so and becomes final with its graphics. A `labels` review stores no graphics and is left
     * as it is. Best effort.
     */
    private function failUnfinishedDeepReview(): void
    {
        try {
            $review = PrReview::where('yak_task_id', $this->task->id)->latest('id')->first();
            $repository = $review === null ? null : Repository::where('slug', $review->repo)->first();

            if ($review === null || $repository === null || ! isset($review->graphics['first'])
                || ! in_array($review->deep_review['status'] ?? null, ['pending', 'running'], true)) {
                return;
            }

            $failure = isset($review->deep_review['held'])
                ? 'The Claude account stayed near its 5-hour limit, so the deep check never started.'
                : 'The job stopped before the deep check finished.';
            $review->update(['deep_review' => [
                ...$review->deep_review,
                'status' => 'failed',
                'failure' => $failure,
                'failure_kind' => (isset($review->deep_review['held']) ? ReviewFailureKind::UsageLimit : ReviewFailureKind::Other)->value,
                'resets_at' => $review->deep_review['held']['until'] ?? null,
            ]]);
            app(FirstReviewStatus::class)->finish($review, $repository, 'failed');
        } catch (\Throwable $e) {
            Log::warning('Could not mark the unfinished deep review as failed', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);
        }
    }

    private function runTask(AgentRunner $agent): void
    {
        $repository = Repository::where('slug', $this->task->repo)->first();

        // A review a person asked for once runs while reviews are off for the repository.
        if ($repository === null || (! $repository->settings()->reviewEnabled() && ($this->metadata()['skip_bypass'] ?? null) !== ReviewSkipCode::ReviewDisabled->value)) {
            $this->handleError('Repository missing or Yak checks not enabled');

            return;
        }

        // Normally already claimed by the ClaimsTaskAtomically middleware
        // before this method ran; claimTask() is idempotent per instance,
        // so this is the actual claim only when handle() is called
        // directly (as in tests), bypassing the middleware pipeline.
        if (! $this->claimTask()) {
            return;
        }

        $metadata = $this->metadata();

        // The diff since the last reviewed commit is empty, so there is nothing to review or post.
        if (($metadata['review_scope'] ?? 'full') === 'incremental'
            && ($metadata['incremental_base_sha'] ?? null) !== null
            && $metadata['incremental_base_sha'] === ($metadata['head_sha'] ?? null)) {
            $this->task->update([
                'status' => TaskStatus::Success,
                'completed_at' => now(),
                'result_summary' => 'No new commits since the last check',
            ]);
            TaskLogger::info($this->task, 'No new commits since the last check; skipping it', ['head_sha' => $metadata['head_sha']]);

            return;
        }

        if ($this->isWaitingForDeepReviewPlace($metadata)) {
            $this->returnToQueue(30);

            return;
        }

        $server = rescue(fn (): ?string => app(SandboxPlacement::class)->placeReview($this->task, $repository));

        if ($server === null) {
            $this->returnToQueue(30);

            return;
        }

        $startedAt = now()->getTimestamp();
        $sandbox = app(IncusSandboxManager::class);
        $containerName = null;
        $hasAgentAnswered = false;
        $retryAfterSeconds = null;
        $runnerFault = null;
        $recorder = RunRecorder::start($this->task, TaskRunKind::Review, self::class, $this->task->dispatched_at ?? $this->queuedAt, 'yak-one-shots');

        TaskLogger::info($this->task, 'Picked up check task', ['pr' => $this->task->pr_url]);
        app(ReviewCheck::class)->start($this->task, $repository, $metadata);

        try {
            $this->sandboxIsLimited = $repository->isPublicOnGitHub();
            $containerName = $sandbox->create($this->task, $repository, $this->sandboxIsLimited, $server);
            $recorder->mark('sandbox_create');
            TaskLogger::info($this->task, 'Sandbox created', ['container' => $containerName]);

            $this->checkoutPrHead($sandbox, $containerName, $repository, $metadata);
            $promptContext = $this->buildPromptContext($sandbox, $containerName, $repository, $metadata, $recorder);
            $recorder->mark('git_prepare');

            $readFileAtHead = fn (string $path): ?string => $this->readFileAtHead($sandbox, $containerName, $path, $metadata);

            // A retry (a released job, or a resume after a deploy) starts with a new sandbox but
            // must not post the fast review again; it only finishes a deep review left unfinished.
            $postedReview = PrReview::where('yak_task_id', $this->task->id)
                ->where('commit_sha_reviewed', (string) $metadata['head_sha'])
                ->first();
            if ($postedReview !== null) {
                $recorder->noChanges();
                $plan = in_array($postedReview->deep_review['status'] ?? null, ['pending', 'running'], true)
                    ? DeepReviewPlan::fromArray($postedReview->deep_review ?? [])
                    : DeepReviewPlan::none();
                if ($plan->shouldRun) {
                    // The deep run records its own task run, so the fast run closes first.
                    $recorder->finish();
                }
                $deepSummary = $this->runDeepReview($agent, $repository, $postedReview, $plan, $containerName, $metadata, $promptContext, $startedAt, $readFileAtHead);
                if (! $plan->shouldRun) {
                    app(ReviewCheck::class)->complete($this->task, $postedReview);
                }

                if ($this->isStopped()) {
                    return;
                }

                $this->task->update([
                    'status' => TaskStatus::Success,
                    'completed_at' => now(),
                    'result_summary' => "Checked PR #{$metadata['pr_number']}, result already posted{$deepSummary}",
                    'model_used' => config('yak.default_model'),
                ]);
                TaskLogger::info($this->task, 'Result already posted for this commit; skipped the first check');

                return;
            }

            $prompt = YakPromptBuilder::taskPrompt($this->task, $promptContext);

            $request = new AgentRunRequest(
                prompt: $prompt,
                systemPrompt: YakPromptBuilder::systemPrompt($this->task),
                containerName: $containerName,
                timeoutSeconds: $this->agentSeconds($startedAt),
                maxBudgetUsd: (float) config('yak.max_budget_per_task'),
                maxTurns: (int) config('yak.max_turns'),
                model: (string) config('yak.default_model'),
                resumeSessionId: null,
                mcpConfigPath: $this->isLimited() ? null : config('yak.mcp_config_path'),
                task: $this->task,
            );

            $recorder->agentStarted($request);
            $agentStartedAt = now();
            $result = $agent->run($request);
            $hasAgentAnswered = true;
            $agentFinishedAt = now();
            $recorder->agentFinished($result);

            TaskMetricsAccumulator::record($this->task, $result);

            if (! $result->isError) {
                DailyCost::accumulate($result->costUsd);
            }

            // The review reads files from the sandbox for its comments, so it is not posted without the server.
            app(SandboxServers::class)->waitForAnswer($server);

            // The agent can finish after a cancel, when its server did not take the delete.
            if ($this->isStopped()) {
                if (! $this->task->isTakenOver()) {
                    app(ReviewCheck::class)->failed($this->task);
                }

                return;
            }

            if ($result->isError) {
                $this->handleError($result->resultSummary ?: 'Agent returned an error', $result->stop());

                return;
            }

            try {
                $parsed = app(ReviewOutputParser::class)->parse($result->resultSummary);
            } catch (\Throwable $e) {
                TaskLogger::error($this->task, 'Failed to parse agent check output', [
                    'error' => $e->getMessage(),
                    'raw_output' => mb_substr($result->resultSummary, 0, 10000),
                ]);

                $recorder->failed($e, 'review_parse');
                $this->failureKind = ReviewFailureKind::Output;

                throw $e;
            }

            [$review, $plan] = $this->postReview(
                $repository,
                $parsed,
                $metadata,
                $result->resultSummary,
                $readFileAtHead,
                $promptContext,
                $result,
                $agentStartedAt,
                $agentFinishedAt,
            );
            $recorder->mark('post_agent');
            app(ReviewCheck::class)->firstReviewPosted($this->task, $plan, $this->postedFindings);

            if ($plan->shouldRun) {
                // The deep run records its own task run, so the fast run closes first.
                $recorder->finish();
            }
            $deepSummary = $this->runDeepReview($agent, $repository, $review, $plan, $containerName, $metadata, $promptContext, $startedAt, $readFileAtHead);

            if ($this->isStopped()) {
                return;
            }

            $this->task->update([
                'status' => TaskStatus::Success,
                'completed_at' => now(),
                'result_summary' => "Checked PR #{$metadata['pr_number']}: " . count($parsed->findings) . ' findings' . $deepSummary,
                'model_used' => config('yak.default_model'),
            ]);

            TaskLogger::info($this->task, 'Check posted', ['findings' => count($parsed->findings)]);
        } catch (DeepReviewHeld $held) {
            // The fast review is posted; the retry finds it and runs only the deep pass once the window resets.
            $retryAfterSeconds = max(30, (int) ceil(now()->diffInSeconds($held->until)));
        } catch (AccountSlotUnavailable) {
            // Every turn slot of the account is taken: the task goes back to the queue once its sandbox is gone.
            $retryAfterSeconds = 30;
        } catch (ClaudeAuthException $e) {
            Log::error('RunYakReviewJob auth failure', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);
            $recorder->failed($e, 'claude_auth');
            $this->handleError($e->getMessage());
        } catch (\Throwable $e) {
            $runnerFault = RunnerFault::from($e, $server, $hasAgentAnswered);

            if ($runnerFault !== null) {
                Log::warning('A sandbox server failed a review', ['task_id' => $this->task->id, 'server' => $server, 'error' => $runnerFault->getMessage()]);
                $recorder->failed($runnerFault, RunnerFault::category($runnerFault));
            } else {
                Log::error('RunYakReviewJob failed', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);
                $recorder->failed($e);
                $this->handleError($e->getMessage());
            }
        } finally {
            $recorder->closePostAgent();

            try {
                if ($containerName !== null) {
                    $this->destroySandbox($sandbox, $containerName, $server);
                    $recorder->mark('teardown');
                }
            } finally {
                $recorder->finish();

                if ($runnerFault !== null) {
                    $this->runOnAnotherServer($server, $runnerFault);
                } elseif ($retryAfterSeconds !== null) {
                    $this->returnToQueue($retryAfterSeconds);
                }
            }
        }
    }

    /**
     * A runner that hangs keeps the sandbox until the cleanup finds it, and never fails the review for it.
     */
    private function destroySandbox(IncusSandboxManager $sandbox, string $containerName, string $server): void
    {
        $current = $this->task->fresh();

        // A newer run on the same server uses the same name, and replaced this run's sandbox when it made its own.
        if ($current?->status === TaskStatus::Running && $this->task->isTakenOver() && $sandbox->containerName($current) === $containerName) {
            return;
        }

        if ($server === SandboxReference::LOCAL) {
            $sandbox->destroy($containerName);

            return;
        }

        rescue(fn () => $sandbox->destroy($containerName));
    }

    private function runOnAnotherServer(string $server, SandboxCommandFailed $fault): void
    {
        // First of all, so that no error below leaves the task Running without a worker.
        if (! $this->returnToQueue(5, isAttempt: true)) {
            return;
        }

        rescue(fn () => app(SandboxPlacement::class)->avoid($this->task, $server));

        if ($fault instanceof SandboxNotCreated && $fault->isServerFault) {
            rescue(fn () => app(SandboxServers::class)->pause($server));
        }

        $reason = match (true) {
            $fault instanceof SandboxServerUnreachable => "{$server} stopped answering.",
            $fault instanceof SandboxNotCreated => "The sandbox could not be made on {$server}.",
            default => "The check could not run on {$server}.",
        };
        TaskLogger::warning($this->task, "{$reason} The check starts again on another server.");
    }

    /**
     * Whether only the deep pass is left and its Claude account runs its full number of deep reviews. Asked
     * before the sandbox starts, so a waiting review does not build one on every try.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function isWaitingForDeepReviewPlace(array $metadata): bool
    {
        $review = PrReview::where('yak_task_id', $this->task->id)
            ->where('commit_sha_reviewed', (string) ($metadata['head_sha'] ?? ''))
            ->first();

        if (($review->deep_review['status'] ?? null) !== 'pending') {
            return false;
        }

        $account = app(ClaudeAccountResolver::class)->routedAccountFor($this->task->repo, ClaudeAccountWork::Reviews)?->standIn();

        return $account !== null && ! app(AccountConcurrency::class)->hasRoomForDeepReview($account);
    }

    /**
     * Whether a person cancelled this run, also when they started the review again since.
     *
     * @phpstan-impure
     */
    private function isStopped(): bool
    {
        return $this->task->isTakenOver() || $this->task->fresh()?->status === TaskStatus::Cancelled;
    }

    /** What is left of this job for an agent run: the start of the sandbox and an earlier run already used some of it. */
    private function agentSeconds(int $startedAt): int
    {
        return max(60, $this->timeout - (now()->getTimestamp() - $startedAt) - self::AGENT_SHUTDOWN_BUFFER_SECONDS);
    }

    /**
     * Runs the deep pass when the plan calls for it, with the time left in this job.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $promptContext
     * @param  \Closure(string): ?string  $readFileAtHead
     * @return string the suffix for the task's result summary
     */
    private function runDeepReview(
        AgentRunner $agent,
        Repository $repository,
        PrReview $review,
        DeepReviewPlan $plan,
        string $containerName,
        array $metadata,
        array $promptContext,
        int $startedAt,
        \Closure $readFileAtHead,
    ): string {
        if (! $plan->shouldRun) {
            return '';
        }

        app(DeepReviewRunner::class)->run(
            $this->task,
            $repository,
            $review,
            $plan,
            $containerName,
            $metadata,
            $promptContext,
            $agent,
            $this->agentSeconds($startedAt),
            $readFileAtHead,
            $this->reReviewFooter(),
            $this->isLimited(),
        );

        return ', deep check ' . ($review->deep_review['status'] ?? 'failed');
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $this->task->context, true) ?: [];

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function checkoutPrHead(IncusSandboxManager $sandbox, string $containerName, Repository $repository, array $metadata): void
    {
        $workspace = IncusSandboxManager::workspacePath();
        $prNumber = (int) $metadata['pr_number'];
        $headSha = (string) $metadata['head_sha'];

        // Use a locally-generated branch name rooted at the PR number so
        // the checkout never depends on whatever happens to be stored in
        // $task->branch_name (which other jobs mutate for push flows).
        $localBranch = "yak-review/pr-{$prNumber}";

        $sandbox->injectGitCredentials($containerName, $repository, needsWrite: false);

        // Fetch the exact base recorded at intake, not a moving branch or
        // the potentially stale base branch inside the sandbox snapshot.
        $fetchBase = $sandbox->run(
            $containerName,
            "cd {$workspace} && git fetch origin " . escapeshellarg((string) $metadata['base_sha']),
            timeout: 60,
        );
        if ($fetchBase->exitCode() !== 0) {
            throw new \RuntimeException('Could not fetch the base commit of the check.');
        }

        // Fetch the PR's head commit and check it out at the exact SHA
        // stored on the task. Pinning to the SHA guards against races with
        // new pushes that arrive between enqueue and execution.
        $fetchHead = $sandbox->run(
            $containerName,
            "cd {$workspace} && git fetch origin pull/{$prNumber}/head:" . escapeshellarg($localBranch),
            timeout: 60,
        );
        $checkout = $sandbox->run(
            $containerName,
            "cd {$workspace} && git checkout " . escapeshellarg($headSha),
            timeout: 30,
        );
        if ($fetchHead->exitCode() !== 0 || $checkout->exitCode() !== 0) {
            throw new \RuntimeException('Could not check out the head commit.');
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function buildPromptContext(
        IncusSandboxManager $sandbox,
        string $containerName,
        Repository $repository,
        array &$metadata,
        RunRecorder $recorder,
    ): array {
        $workspace = IncusSandboxManager::workspacePath();
        $head = (string) $metadata['head_sha'];

        $scope = (string) ($metadata['review_scope'] ?? 'full');
        $incrementalBase = $metadata['incremental_base_sha'] ?? null;

        $effectiveBase = $scope === 'incremental' && $incrementalBase !== null
            ? (string) $incrementalBase
            : (string) $metadata['base_sha'];

        if ($scope === 'incremental' && $incrementalBase !== null) {
            $fetchResult = $sandbox->run(
                $containerName,
                // After a force-push the last reviewed commit is not in the branch, and fixes made since can be gone.
                "cd {$workspace} && git fetch origin " . escapeshellarg((string) $incrementalBase) . ' && git merge-base --is-ancestor ' . escapeshellarg((string) $incrementalBase) . ' ' . escapeshellarg($head),
                timeout: 30,
            );

            if ($fetchResult->exitCode() !== 0) {
                Log::warning('Incremental base SHA not fetchable or not in the branch, degrading to full', [
                    'task_id' => $this->task->id,
                    'base_sha' => $incrementalBase,
                ]);

                $scope = 'full';
                $effectiveBase = (string) $metadata['base_sha'];
                $metadata['review_scope'] = 'full';
                $metadata['incremental_base_sha'] = null;

                $this->task->update([
                    'context' => json_encode($metadata),
                ]);
            }
        }

        $diffStat = $sandbox->run(
            $containerName,
            "cd {$workspace} && git diff --stat " . escapeshellarg($effectiveBase) . '...' . escapeshellarg($head),
            timeout: 30,
        )->output();

        $changedList = $sandbox->run(
            $containerName,
            "cd {$workspace} && git diff --name-only -z " . escapeshellarg($effectiveBase) . '...' . escapeshellarg($head),
            timeout: 30,
        )->output();

        $changedFiles = $this->paths($changedList);
        $pullRequestFiles = [];

        // A merge of the base branch brings in files the pull request does not change: they are not its new commits.
        if ($scope === 'incremental') {
            $ownList = $sandbox->run(
                $containerName,
                // The stored base commit can be older than the merge, so the base branch itself decides.
                "cd {$workspace} && base=$(git fetch -q origin " . escapeshellarg('refs/heads/' . ($metadata['base_ref'] ?? $repository->default_branch)) . ' 2>/dev/null && git rev-parse FETCH_HEAD || echo ' . escapeshellarg((string) $metadata['base_sha']) . ') && git diff --name-only -z "$base"...' . escapeshellarg($head),
                timeout: 30,
            );

            if ($ownList->exitCode() === 0) {
                $pullRequestFiles = $this->paths($ownList->output());
                $changedFiles = array_values(array_intersect($changedFiles, $pullRequestFiles));
            }
        }

        /** @var array<int, string> $pathExcludes */
        $pathExcludes = $repository->settings()->reviewPathExcludes()
            ?? (array) config('yak.pr_review.default_path_excludes', []);

        $changedFiles = array_values(array_filter(
            $changedFiles,
            fn (string $f): bool => ! PathMatcher::matches($f, $pathExcludes),
        ));

        $isDeepReviewAvailable = $repository->settings()->deepReviewEnabled();
        if ($isDeepReviewAvailable) {
            $this->diffStats = $this->diffStats($sandbox, $containerName, $effectiveBase, $head, $pathExcludes, $pullRequestFiles === [] ? null : $changedFiles);
            $recorder->gitStats([
                'commits' => 0,
                'files' => $this->diffStats['files_changed'],
                'insertions' => $this->diffStats['lines_added'],
                'deletions' => $this->diffStats['lines_removed'],
            ]);
        }

        $needsPriorFindings = $scope === 'incremental' || $repository->approvalLevel() >= 2;
        $priorFindings = $needsPriorFindings && $this->task->pr_url !== null
            ? app(PriorFindingsHydrator::class)->hydrate(
                $repository->github_full_name,
                (int) $metadata['pr_number'],
                $this->task->pr_url,
                $changedFiles,
                includeResolved: $repository->approvalLevel() >= 2,
                readFileAtHead: fn (string $path): ?string => $this->readFileAtHead($sandbox, $containerName, $path, $metadata),
            )
            : [];

        return [
            'prNumber' => (int) $metadata['pr_number'],
            'prTitle' => (string) $metadata['title'],
            'prBody' => (string) $metadata['body'],
            'prAuthor' => (string) $metadata['author'],
            'baseBranch' => (string) ($metadata['base_ref'] ?? $repository->default_branch),
            'reviewBase' => $effectiveBase,
            'headBranch' => (string) ($metadata['head_ref'] ?? ''),
            'diffSummary' => trim($diffStat),
            'reviewScope' => $scope,
            'changedFiles' => $changedFiles,
            'pullRequestBase' => (string) $metadata['base_sha'],
            'otherFiles' => array_values(array_filter(
                array_diff($pullRequestFiles, $changedFiles),
                fn (string $file): bool => ! PathMatcher::matches($file, $pathExcludes),
            )),
            'repoAgentInstructions' => $repository->settings()->agentInstructions(),
            'pathExcludes' => $pathExcludes,
            'linearTicket' => $this->isLimited() ? null : $this->tryFetchLinearTicket($metadata),
            'priorFindings' => $priorFindings,
            'deepReviewAvailable' => $isDeepReviewAvailable,
            'deepReviewHints' => $this->task->pr_url !== null
                ? app(StaleDeepReviews::class)->hints($this->task->pr_url, (string) $head)
                : [],
        ];
    }

    /**
     * Keeps on Yak's last fix of a finding why this review did not accept it, for the person who reads what Yak tried.
     */
    private function keepReviewAnswer(ParsedPriorFinding $prior, ?PrReviewComment $comment): void
    {
        $findingId = $prior->commentId < 0 ? -$prior->commentId : ($comment === null ? null : PrReviewFinding::query()->where('pr_review_comment_id', $comment->id)->value('id'));

        if ($findingId === null || trim($prior->replyBody) === '') {
            return;
        }

        ReviewAddressItem::query()->where('pr_url', $this->task->pr_url)->where('item_key', "finding:{$findingId}")->where('status', 'fixed')
            ->where('created_at', '<=', $this->task->created_at)->latest('id')->first()
            ?->update(['review_answer' => Str::limit(trim($prior->replyBody), 1000)]);
    }

    /**
     * Sends the replies on closed findings that GitHub did not take in an earlier review. No review looks at a closed
     * finding again, so nothing else would send them. An open one is answered together with its new verdict.
     */
    private function sendPendingReplies(GitHubAppService $github, int $installationId, Repository $repository, int $prNumber): void
    {
        $sent = PrReviewComment::query()
            ->whereHas('review', fn ($query) => $query->where('pr_url', $this->task->pr_url))
            ->whereNotNull('pending_reply')
            // An answer posted since then replaces the pending one.
            ->whereNull('resolution_reply_github_id')
            ->whereIn('resolution_status', [ParsedPriorFinding::STATUS_FIXED, ParsedPriorFinding::STATUS_WITHDRAWN])
            ->get()
            ->filter(fn (PrReviewComment $comment): bool => $this->replyToEarlierFinding($github, $installationId, $repository, $prNumber, $comment, (string) $comment->resolution_status, (string) $comment->pending_reply));

        $github->resolveReviewThreadsOf($installationId, $repository->github_full_name, $prNumber, array_values($sent->map(fn (PrReviewComment $comment): int => (int) $comment->github_comment_id)->all()));
    }

    /**
     * Saves the verdict on an earlier finding and replies on its thread. A reply that GitHub does not take is kept for
     * the next review.
     */
    private function replyToEarlierFinding(GitHubAppService $github, int $installationId, Repository $repository, int $prNumber, PrReviewComment $comment, string $status, string $body): bool
    {
        $replyId = null;
        $isPosted = false;

        try {
            $reply = $github->replyToReviewComment($installationId, $repository->github_full_name, $prNumber, (int) $comment->github_comment_id, $body);
            $replyId = isset($reply['id']) ? (int) $reply['id'] : null;
            $isPosted = true;
        } catch (\Throwable $e) {
            TaskLogger::warning($this->task, 'Failed to post prior-finding reply', [
                'comment_id' => $comment->github_comment_id,
                'error' => $e->getMessage(),
            ]);
        }

        $comment->update([
            'resolution_status' => $status,
            'resolution_reply_github_id' => $replyId,
            'pending_reply' => $isPosted || trim($body) === '' ? null : $body,
        ]);

        return $isPosted;
    }

    /**
     * The paths of `git diff --name-only -z`, spelled as `--numstat -z` spells them.
     *
     * @return list<string>
     */
    private function paths(string $output): array
    {
        return array_values(array_filter(explode("\0", rtrim($output, "\n")), fn (string $path): bool => $path !== ''));
    }

    /**
     * Counts added and removed lines of the reviewed diff, leaving excluded paths out.
     * A binary file shows `-` for both counts: it adds no lines and counts as one file.
     * `code_lines` leaves out the paths the deep review's large-change rule ignores, such as tests and docs.
     *
     * @param  array<int, string>  $pathExcludes
     * @param  list<string>|null  $onlyFiles  the files to count, or null for all of them
     * @return array{lines_added: int, lines_removed: int, files_changed: int, code_lines: int}
     */
    private function diffStats(IncusSandboxManager $sandbox, string $containerName, string $base, string $head, array $pathExcludes, ?array $onlyFiles = null): array
    {
        $output = $sandbox->run(
            $containerName,
            'cd ' . IncusSandboxManager::workspacePath() . ' && git diff --numstat -z ' . escapeshellarg($base) . '...' . escapeshellarg($head),
            timeout: 30,
        )->output();

        $stats = ['lines_added' => 0, 'lines_removed' => 0, 'files_changed' => 0, 'code_lines' => 0];
        $ignored = (array) config('yak.pr_review.deep.large_change_ignore', []);
        foreach (Numstat::parse($output) as $path => [$added, $removed]) {
            $path = (string) $path;
            if (PathMatcher::matches($path, $pathExcludes) || ($onlyFiles !== null && ! in_array($path, $onlyFiles, true))) {
                continue;
            }

            $stats['lines_added'] += (int) $added;
            $stats['lines_removed'] += (int) $removed;
            $stats['files_changed']++;
            if (! PathMatcher::matches($path, $ignored)) {
                $stats['code_lines'] += (int) $added + (int) $removed;
            }
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, string>|null
     */
    private function tryFetchLinearTicket(array $metadata): ?array
    {
        $haystack = ((string) ($metadata['body'] ?? '')) . "\n" . ((string) ($metadata['title'] ?? ''));
        $identifier = LinearIdentifierExtractor::firstFrom($haystack);

        if ($identifier === null) {
            return null;
        }

        if (LinearOauthConnection::query()->exists() === false) {
            return null;
        }

        try {
            $issue = app(LinearIssueFetcher::class)->fetch($identifier);

            if ($issue === null) {
                return null;
            }

            $comments = $this->ticketComments($identifier);

            return [
                'identifier' => (string) $issue['identifier'],
                'title' => (string) $issue['title'],
                'description' => implode("\n\n", [(string) $issue['description'], ...($comments === [] ? [] : ['Comments on the ticket, the newest last:', ...$comments])]),
                'url' => (string) $issue['url'],
            ];
        } catch (\Throwable $e) {
            Log::info('Linear fetch failed for review', [
                'identifier' => $identifier,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The comments of a ticket in a public team that everybody may read. A review can quote a comment, and everybody who can
     * open the repository reads the review. Without its comments the ticket is still worth reading.
     *
     * @return list<string>
     */
    private function ticketComments(string $identifier): array
    {
        try {
            if (! app(LinearTickets::class)->isOpenTo(null) || app(LinearIssueClient::class)->lookup($identifier)->snapshot?->isTeamPrivate !== false) {
                return [];
            }

            return array_map(
                fn (array $comment): string => "{$comment['author']}, " . substr($comment['createdAt'], 0, 10) . ":\n" . trim($comment['body']),
                app(LinearIssueFetcher::class)->fetchWithComments($identifier)['comments'] ?? [],
            );
        } catch (\Throwable $exception) {
            Log::info('Linear comments fetch failed for review', ['identifier' => $identifier, 'error' => $exception->getMessage()]);

            return [];
        }
    }

    /**
     * @param  array<int, string>  $pathExcludes
     */
    private function filterFindings(ParsedReview $parsed, array $pathExcludes): ParsedReview
    {
        $allowed = array_values(array_filter(
            $parsed->findings,
            fn ($f): bool => ! PathMatcher::matches($f->file, $pathExcludes),
        ));

        return new ParsedReview(
            summary: $parsed->summary,
            verdict: $parsed->verdict,
            verdictDetail: $parsed->verdictDetail,
            findings: $allowed,
            priorFindings: $parsed->priorFindings,
            risk: $parsed->risk,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function readFileAtHead(IncusSandboxManager $sandbox, string $containerName, string $path, array $metadata): ?string
    {
        $result = $sandbox->run(
            $containerName,
            'cd ' . IncusSandboxManager::workspacePath() . ' && git show ' . escapeshellarg((string) $metadata['head_sha'] . ':' . $path),
            timeout: 30,
        );

        return $result->exitCode() === 0 ? $result->output() : null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  \Closure(string): ?string  $readFileAtHead
     * @param  array<string, mixed>  $promptContext
     * @return array{0: PrReview, 1: DeepReviewPlan} the stored review and the plan for the deep pass
     */
    private function postReview(
        Repository $repository,
        ParsedReview $parsed,
        array $metadata,
        string $agentOutput,
        \Closure $readFileAtHead,
        array $promptContext,
        AgentRunResult $firstRun,
        CarbonInterface $firstRunStartedAt,
        CarbonInterface $firstRunFinishedAt,
    ): array {
        $unfiltered = $parsed;
        $parsed = $this->filterFindings($parsed, $repository->settings()->reviewPathExcludes()
            ?? (array) config('yak.pr_review.default_path_excludes', []));
        $installationId = (int) config('yak.channels.github.installation_id');
        $maxFindings = (int) config('yak.pr_review.max_findings_per_review', 20);
        $github = app(GitHubAppService::class);
        $prNumber = (int) $metadata['pr_number'];

        $priorFindings = $parsed->priorFindings;
        $rollupLine = '';
        // Answered fixes this review did not look at again: they wait for a review that confirms them.
        $unconfirmed = [];

        $this->sendPendingReplies($github, $installationId, $repository, $prNumber);

        if ($priorFindings !== []) {
            // Threads of findings that no longer apply (fixed or withdrawn) are resolved once the reply is on them.
            $noLongerApplies = [];
            $existingComments = PrReviewComment::query()
                // The ids come from the review's output, so they never reach another pull request.
                ->whereHas('review', fn ($query) => $query->where('pr_url', $this->task->pr_url))
                ->whereIn('github_comment_id', array_map(fn ($pf) => $pf->commentId, $priorFindings))
                ->get()
                ->keyBy('github_comment_id');

            foreach ($priorFindings as $pf) {
                // A finding without a comment has no thread to reply on.
                if ($pf->commentId < 0) {
                    PrReviewFinding::query()->withoutThread((string) $this->task->pr_url)->whereKey(-$pf->commentId)
                        // Untouched says nothing new about a finding a person will not fix.
                        ->when($pf->status === ParsedPriorFinding::STATUS_UNTOUCHED, fn ($query) => $query->where(fn ($open) => $open->whereNull('resolution_status')->orWhere('resolution_status', '!=', PrReviewFinding::STATUS_WONT_FIX)))
                        ->update(['resolution_status' => $pf->status]);
                }

                $row = $existingComments->get($pf->commentId);

                if ($pf->status === ParsedPriorFinding::STATUS_STILL_OUTSTANDING) {
                    $this->keepReviewAnswer($pf, $row);
                }

                if ($row === null) {
                    continue;
                }

                // A finding an address turn already answered and marked fixed or won't fix is re-judged here: a confirmed
                // fix resolves the thread without a second reply, and only a different verdict replies.
                $wasAnswered = $row->resolution_reply_github_id !== null
                    && in_array($row->resolution_status, [ParsedPriorFinding::STATUS_FIXED, PrReviewFinding::STATUS_WONT_FIX], true);

                $wasOutstanding = $row->resolution_status === ParsedPriorFinding::STATUS_STILL_OUTSTANDING;

                if ($row->resolution_reply_github_id !== null && ! $wasAnswered && ! $wasOutstanding) {
                    // Already handled on a prior attempt — idempotent skip.
                    continue;
                }

                if ($wasOutstanding && in_array($pf->status, [ParsedPriorFinding::STATUS_STILL_OUTSTANDING, ParsedPriorFinding::STATUS_UNTOUCHED], true)) {
                    $reply = trim($pf->replyBody) !== '' ? $pf->replyBody : (string) $row->pending_reply;

                    // Without a reply id the author was never told that this one is not solved.
                    if ($row->resolution_reply_github_id === null && $reply !== '') {
                        $this->replyToEarlierFinding($github, $installationId, $repository, $prNumber, $row, ParsedPriorFinding::STATUS_STILL_OUTSTANDING, $reply);
                    }

                    continue;
                }

                if ($wasAnswered && $pf->status === ParsedPriorFinding::STATUS_UNTOUCHED) {
                    $unconfirmed[] = $pf->commentId;

                    continue;
                }

                if ($wasAnswered && $pf->status === ParsedPriorFinding::STATUS_FIXED) {
                    $row->update(['resolution_status' => ParsedPriorFinding::STATUS_FIXED]);
                    $noLongerApplies[] = $pf->commentId;

                    continue;
                }

                if ($pf->status === ParsedPriorFinding::STATUS_UNTOUCHED) {
                    $row->update(['resolution_status' => $pf->status, 'resolution_reply_github_id' => null]);

                    continue;
                }

                $isPosted = $this->replyToEarlierFinding($github, $installationId, $repository, $prNumber, $row, $pf->status, $pf->replyBody);

                if ($isPosted && in_array($pf->status, [ParsedPriorFinding::STATUS_FIXED, ParsedPriorFinding::STATUS_WITHDRAWN], true)) {
                    $noLongerApplies[] = $pf->commentId;
                }
            }

            if ($noLongerApplies !== []) {
                $github->resolveReviewThreadsOf($installationId, $repository->github_full_name, $prNumber, $noLongerApplies);
            }
        }

        $findings = array_slice($parsed->findings, 0, $maxFindings);
        $this->postedFindings = $parsed->findings;

        if ($priorFindings !== []) {
            $rollupLine = app(PriorFindingsRollup::class)->render($priorFindings, count($findings));
        }

        // Ask GitHub which (file, line) pairs live inside a diff hunk —
        // only those can carry a review comment without being rejected
        // with a 422. Everything else gets rolled into the review body.
        // An incomplete list never reaches the approval policy: on failure the
        // empty list holds approval and every finding goes into the review body.
        try {
            $prFiles = $github->listPullRequestFilesOrFail($installationId, $repository->github_full_name, $prNumber);
        } catch (\Throwable $e) {
            TaskLogger::warning($this->task, 'Could not list pull request files; approval is held', ['error' => $e->getMessage()]);
            $prFiles = [];
        }
        $validLines = GitHubDiffLines::buildMap($prFiles);

        $style = $repository->settings()->reviewCommentStyle();
        $placed = ReviewLineComments::place(
            $findings, $validLines, $readFileAtHead, $agentOutput,
            task: $this->task,
            commentFor: $style === 'plain' ? fn (ReviewFinding $finding, string $body): string => ReviewWording::fastComment($finding, $body) : null,
        );

        if ($placed->outOfDiff !== []) {
            TaskLogger::info($this->task, 'Some findings landed outside the diff hunks, folded into the comment body', [
                'out_of_diff_count' => count($placed->outOfDiff),
                'line_comment_count' => count($placed->lineComments),
            ]);
        }

        $counts = ReviewWording::tally(array_column($parsed->findings, 'severity'));
        $hasInlineComments = $placed->lineComments !== [];
        $rendered = $this->renderReviewBody($parsed, $placed->nitpicks, $placed->outOfDiff, $style, $counts, $hasInlineComments);

        $metadata['pr_url'] = $this->task->pr_url;
        $decision = app(ReviewApprovalPolicy::class)->evaluate($repository, $unfiltered, $metadata, $prFiles);

        $plan = DeepReviewPlan::none('repository_off');
        $deepLine = '';
        if ($repository->settings()->deepReviewEnabled()) {
            try {
                $plan = app(DeepReviewPlanner::class)->plan(
                    $repository,
                    $unfiltered,
                    $agentOutput,
                    array_values(array_map('strval', (array) ($promptContext['changedFiles'] ?? []))),
                    $this->diffStats,
                    $prFiles,
                    $decision['classification'],
                    ['base' => ['sha' => $metadata['base_sha']], 'head' => ['sha' => $metadata['head_sha']]],
                );
            } catch (\Throwable $e) {
                TaskLogger::warning($this->task, 'Could not plan a deep check; posting the first check alone', ['error' => $e->getMessage()]);
                $plan = DeepReviewPlan::none('planner_failed', $this->diffStats['code_lines']);
                // A repository with the deep pass on never approves without it.
                if ($decision['candidate'] === 'APPROVE') {
                    $decision['event'] = $decision['candidate'] = 'COMMENT';
                    $decision['reasons'][] = 'The deep check could not be planned. Approval is held.';
                }
            }
        }
        if ($plan->shouldRun) {
            // Yak never approves before the deep pass has run. A request for changes stands.
            if ($decision['candidate'] === 'APPROVE') {
                $decision['event'] = $decision['candidate'] = 'COMMENT';
                $decision['reasons'][] = 'A deep check is still running.';
            }
            $deepLine = ReviewWording::statusLine('running', $style, $plan->reasonSentence(), isset($metadata['review_check_run_id']));
        }

        // A plain review keeps its located findings for the graphics; only a final review carries the table.
        $isPlain = $style === 'plain';
        $items = $isPlain ? $this->reviewItems($findings) : [];
        $table = $isPlain && ! $plan->shouldRun ? FindingsTable::text($items, (string) $this->task->pr_url) : '';

        $policyNote = '';
        if ($decision['mode'] !== 'off') {
            $policyNote = "\n\n<details><summary>Yak check policy</summary>\n\n"
                . "Mode: {$decision['mode']}. DEFCON {$decision['level']}. Decision: {$decision['candidate']}.\n\n"
                . implode("\n", array_map(fn (string $reason): string => '- ' . $reason, $decision['reasons']))
                . "\n\nApproval is not merge authorization. A human still merges.\n</details>";
            TaskLogger::info($this->task, 'Approval policy evaluated', $decision + [
                'head_sha' => $metadata['head_sha'], 'base_sha' => $metadata['base_sha'],
            ]);
        }

        $parts = new ReviewBodyParts($rollupLine, $rendered->verdict, $table, $this->withSecondRoundHint($rendered->after . $policyNote, $parsed, $repository));
        $body = $this->withStatusLine($deepLine, $parts);

        try {
            $response = $github->createPullRequestReview(
                $installationId,
                $repository->github_full_name,
                $prNumber,
                $body,
                $decision['event'],
                $placed->lineComments,
                (string) $metadata['head_sha'],
            );
        } catch (PullRequestReviewRejected $e) {
            // GitHub rejects line comments whose line number isn't inside a
            // diff hunk. Rather than lose the whole review, fold the
            // non-consider findings into the body and submit without
            // per-line comments.
            TaskLogger::warning($this->task, 'GitHub rejected line comments, falling back to body-only comment', [
                'error' => $e->getMessage(),
                'line_comment_count' => count($placed->lineComments),
            ]);

            $allNitpicks = array_values(array_filter(
                $findings,
                fn (ReviewFinding $f): bool => $f->severity === 'consider',
            ));
            $counts = ReviewWording::tally(array_column($findings, 'severity'));
            $hasInlineComments = false;
            $rendered = $this->renderReviewBodyWithInlineFindings($parsed, $findings, $allNitpicks, $style, $counts);
            // A rejected submission is never retried as an approval.
            $decision['event'] = 'COMMENT';
            $parts = new ReviewBodyParts(
                $rollupLine,
                $rendered->verdict,
                $table,
                $this->withSecondRoundHint($rendered->after . $policyNote . "\n\nGitHub rejected the original comments; posted as a comment only.", $parsed, $repository),
            );
            $body = $this->withStatusLine($deepLine, $parts);
            $response = $github->createPullRequestReview(
                $installationId,
                $repository->github_full_name,
                $prNumber,
                $body,
                'COMMENT',
                [],
                (string) $metadata['head_sha'],
            );
            $placed = new PlacedReviewComments;
        }

        // The status line is edited alone later, so the rest of the posted body is kept as it was.
        $bodyAfterStatusLine = match (true) {
            $isPlain => $parts->text(),
            $deepLine !== '' && str_starts_with($body, $deepLine . "\n\n") => substr($body, strlen($deepLine) + 2),
            default => $body,
        };

        $review = PrReview::create([
            'yak_task_id' => $this->task->id,
            'repo' => $repository->slug,
            'pr_number' => (int) $metadata['pr_number'],
            'pr_url' => $this->task->pr_url,
            'github_review_id' => $response['id'] ?? null,
            'commit_sha_reviewed' => (string) $metadata['head_sha'],
            'review_scope' => (string) ($metadata['review_scope'] ?? 'full'),
            'incremental_base_sha' => $metadata['incremental_base_sha'] ?? null,
            'summary' => $parsed->summary,
            'verdict' => $parsed->verdict,
            'risk_assessment' => $decision + [
                'head_sha' => $metadata['head_sha'], 'base_sha' => $metadata['base_sha'],
                'findings_count' => count($parsed->findings),
                'risk' => $unfiltered->risk,
            ],
            'submitted_at' => now(),
            'pipeline' => [
                'first' => [
                    'model' => (string) config('yak.default_model'),
                    'started_at' => $firstRunStartedAt->toIso8601String(),
                    'finished_at' => $firstRunFinishedAt->toIso8601String(),
                    'steps' => $firstRun->numTurns,
                    'cost_usd' => $firstRun->costUsd,
                ],
                'decision' => [
                    'ran' => $plan->shouldRun,
                    'skip' => $plan->skipReason,
                    'reasons' => array_column($plan->reasons, 'text'),
                    'changed_lines' => $plan->changedLines,
                    'large_change_lines' => app(DeepReviewSettings::class)->resolve($repository)['large_change_lines'],
                ],
                'posted_first_at' => now()->toIso8601String(),
                'first_tally' => ReviewWording::tally(array_column($parsed->findings, 'severity')),
            ],
            'deep_review' => $plan->shouldRun ? [
                ...$plan->toArray(),
                'status' => 'pending',
                'fast' => [
                    'findings' => $this->numberedFindings($findings),
                    'summary' => $parsed->summary,
                    'decision' => $decision,
                    'body' => $bodyAfterStatusLine,
                ],
            ] : null,
            'graphics' => $isPlain ? ['first' => [
                'github_review_id' => isset($response['id']) ? (int) $response['id'] : null,
                'is_final' => ! $plan->shouldRun,
                'status_line' => $deepLine,
                'parts' => $parts->toArray(),
                'counts' => $counts,
                'has_inline_comments' => $hasInlineComments,
                'items' => array_map(fn (ReviewItem $item): array => $item->toArray(), $items),
                'details' => ['proof' => null, 'earlier' => app(PriorFindingsRollup::class)->detail($priorFindings), 'checked_by' => null],
                'commit' => (string) $metadata['head_sha'],
                'yak_opened' => $this->isOpenedByYak($repository, $prNumber),
                'applied' => null,
            ]] : null,
        ]);

        $severities = ['must_fix' => 0, 'should_fix' => 0, 'consider' => 0];
        foreach ($parsed->findings as $finding) {
            $severities[$finding->severity] = ($severities[$finding->severity] ?? 0) + 1;
        }

        $suggestions = count(array_filter($placed->suggestions, fn (ReviewSuggestion $suggestion): bool => $suggestion->isSuggestion));

        Telemetry::record('review.submitted', [
            'github_event' => $decision['event'],
            'approval_candidate' => $decision['candidate'],
            'approval_mode' => $decision['mode'],
            'approval_reasons' => $decision['reasons'],
            'risk' => $unfiltered->risk,
            'approval_level' => $decision['level'],
            'concerns_version' => $decision['concerns_version'],
            'touched_concerns' => array_column($decision['classification']['touched_concerns'] ?? [], 'name'),
            'change_kind' => $decision['classification']['change_kind'] ?? null,
            'scope' => (string) ($metadata['review_scope'] ?? 'full'),
            'verdict' => $parsed->verdict,
            'findings' => count($parsed->findings),
            'inline' => count($placed->lineComments),
            'suggestions' => $suggestions,
            'severities' => $severities,
            'prior_findings' => count($priorFindings),
            'body_only_fallback' => $placed->lineComments === [] && $placed->lineCommentFindings === [] && $parsed->findings !== [],
            'pr_number' => (int) $metadata['pr_number'],
            'pr_author' => (string) ($metadata['author'] ?? ''),
        ], task: $this->task, subject: $review);

        if ($decision['event'] === 'APPROVE' && isset($response['id'])) {
            try {
                $currentHead = $github->getPullRequestOrFail($installationId, $repository->github_full_name, $prNumber)['head']['sha'] ?? null;
            } catch (\Throwable) {
                $currentHead = null;
            }
            if ($currentHead !== (string) $metadata['head_sha']) {
                try {
                    $github->dismissPullRequestReviewOrFail(
                        $installationId, $repository->github_full_name, $prNumber, (int) $response['id'],
                        'New commits arrived while Yak was approving. Checking again.',
                    );
                    $review->update(['dismissed_at' => now()]);
                } catch (\Throwable $e) {
                    Log::error('Failed to dismiss stale approval', ['review_id' => $review->id, 'error' => $e->getMessage()]);
                    DismissYakApprovalJob::dispatch($review->id)->delay(now()->addSeconds(30));
                }
            }
        }

        if ($priorFindings !== []) {
            PrReviewComment::query()
                ->whereHas('review', fn ($query) => $query->where('pr_url', $this->task->pr_url))
                ->whereIn('github_comment_id', array_map(fn ($pf) => $pf->commentId, $priorFindings))
                ->whereNotIn('github_comment_id', $unconfirmed)
                ->whereNull('resolved_in_review_id')
                // One that is still open waits for the review that closes it.
                ->whereIn('resolution_status', [ParsedPriorFinding::STATUS_FIXED, ParsedPriorFinding::STATUS_WITHDRAWN])
                ->update(['resolved_in_review_id' => $review->id]);
        }

        // Where Yak can ask for changes or approve, only its newest review may stand on GitHub.
        if ((string) ($metadata['review_scope'] ?? 'full') === 'full' || $repository->approvalLevel() >= 2) {
            $priorReviews = PrReview::where('pr_url', $this->task->pr_url)
                ->whereNull('dismissed_at')
                ->where('id', '!=', $review->id)
                ->get();

            foreach ($priorReviews as $prior) {
                $fastGithubReviewId = $prior->deep_review['fast_github_review_id'] ?? null;

                if ($fastGithubReviewId !== null) {
                    $this->dismissDeepReviewedRow($prior, (int) $fastGithubReviewId, $installationId, $repository->github_full_name, (int) $metadata['pr_number']);

                    continue;
                }

                if ($prior->github_review_id !== null) {
                    try {
                        app(GitHubAppService::class)->dismissPullRequestReviewOrFail(
                            $installationId,
                            $repository->github_full_name,
                            (int) $metadata['pr_number'],
                            (int) $prior->github_review_id,
                            'Superseded by newer commits',
                        );
                    } catch (\Throwable $e) {
                        Log::warning('Failed to dismiss prior review', [
                            'prior_id' => $prior->id,
                            'error' => $e->getMessage(),
                        ]);

                        continue;
                    }
                }

                $prior->update(['dismissed_at' => now()]);
            }
        }

        // GitHub's create-review response is the review object only — the
        // inline comments (and their ids, needed for reaction polling) must
        // be fetched separately. They come back in creation order, which
        // matches the submitted $lineComments order.
        $returnedComments = [];
        if ($placed->lineComments !== [] && isset($response['id'])) {
            try {
                $returnedComments = $github->listReviewComments(
                    $installationId,
                    $repository->github_full_name,
                    $prNumber,
                    (int) $response['id'],
                );
            } catch (\Throwable $e) {
                TaskLogger::warning($this->task, 'Failed to fetch comments after posting, so reaction tracking will miss this check', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $records = ReviewLineComments::record($review, $placed, $returnedComments);

        try {
            app(ReviewFindingRecorder::class)->recordFast($review, $parsed->findings, count($findings), $placed, $records);
        } catch (\Throwable $e) {
            TaskLogger::warning($this->task, 'Could not store the findings of the check', ['error' => $e->getMessage()]);
        }

        if ($plan->shouldRun) {
            $this->storeFastCommentIds($review, $placed, $records);
        }

        if ($isPlain) {
            $this->storeItemCommentIds($review, $placed, $records);

            try {
                AddReviewGraphicsJob::dispatch($review->id, 'first');
            } catch (\Throwable $e) {
                TaskLogger::warning($this->task, 'Could not queue the graphics of the first check', ['error' => $e->getMessage()]);
            }
        }

        return [$review, $plan];
    }

    /**
     * Each finding the author can see as an item of the findings table, in the order of the review.
     *
     * @param  array<int, ReviewFinding>  $findings
     * @return list<ReviewItem>
     */
    private function reviewItems(array $findings): array
    {
        return array_values(array_map(
            fn (ReviewFinding $finding): ReviewItem => new ReviewItem($finding->file, $finding->line, ReviewItem::kindFor($finding->severity)),
            $findings,
        ));
    }

    /**
     * Fills in the GitHub comment id of each item that became a line comment, so the graphics
     * can link to it. An item folded into the body keeps null.
     *
     * @param  list<PrReviewComment>  $records
     */
    private function storeItemCommentIds(PrReview $review, PlacedReviewComments $placed, array $records): void
    {
        if ($records === []) {
            return;
        }

        try {
            ReviewBodyComposer::lock($review->id)->block(10, function () use ($review, $placed, $records): void {
                $review->refresh();
                $graphics = $review->graphics ?? [];
                foreach ($records as $position => $record) {
                    $itemIndex = $placed->indexes[$position] ?? null;
                    if ($itemIndex !== null && isset($graphics['first']['items'][$itemIndex])) {
                        $graphics['first']['items'][$itemIndex]['comment_id'] = $record->github_comment_id;
                    }
                }

                $review->update(['graphics' => $graphics]);
            });
        } catch (\Throwable $e) {
            // The graphics job reads the ids again from the stored comments.
            TaskLogger::warning($this->task, 'Could not store the comment ids of the items', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether Yak opened the pull request, decided once when the first review posts. A failed lookup
     * counts as Yak's own, so no maps are drawn for it.
     */
    private function isOpenedByYak(Repository $repository, int $prNumber): bool
    {
        try {
            return OwnedPullRequest::find($repository->slug, $prNumber) !== null;
        } catch (\Throwable $e) {
            TaskLogger::warning($this->task, 'Could not tell who opened the pull request; treating it as opened by Yak', ['error' => $e->getMessage()]);

            return true;
        }
    }

    private function withStatusLine(string $statusLine, ReviewBodyParts $parts): string
    {
        return $statusLine === '' ? $parts->text() : $statusLine . "\n\n" . $parts->text();
    }

    /**
     * A deep-reviewed row holds two GitHub reviews: the one that carries the final event and the
     * fast review before it. GitHub refuses to dismiss a review that only commented, so each is
     * dismissed only when its stored event was not COMMENT. A failure of one does not stop the
     * other, and the row is marked dismissed once every dismissal that was due has succeeded.
     */
    private function dismissDeepReviewedRow(PrReview $prior, int $fastGithubReviewId, int $installationId, string $repositoryName, int $prNumber): void
    {
        $due = [];
        if ($prior->github_review_id !== null && ($prior->risk_assessment['event'] ?? 'COMMENT') !== 'COMMENT') {
            $due[] = (int) $prior->github_review_id;
        }
        if (($prior->deep_review['fast']['decision']['event'] ?? 'COMMENT') !== 'COMMENT') {
            $due[] = $fastGithubReviewId;
        }

        $allDismissed = true;
        foreach ($due as $githubReviewId) {
            try {
                app(GitHubAppService::class)->dismissPullRequestReviewOrFail($installationId, $repositoryName, $prNumber, $githubReviewId, 'Superseded by newer commits');
            } catch (\Throwable $e) {
                $allDismissed = false;
                Log::warning('Failed to dismiss a review of a prior deep review', ['prior_id' => $prior->id, 'github_review_id' => $githubReviewId, 'error' => $e->getMessage()]);
            }
        }

        if ($allDismissed) {
            $prior->update(['dismissed_at' => now()]);
        }
    }

    /**
     * The findings the author can see, numbered from 1 in the order of the review.
     *
     * @param  array<int, ReviewFinding>  $findings
     * @return list<array{number: int, file: string, line: int, severity: string, category: string, body: string, comment_id: null}>
     */
    private function numberedFindings(array $findings): array
    {
        $numbered = [];
        foreach (array_values($findings) as $index => $finding) {
            $numbered[] = [
                'number' => $index + 1,
                'file' => $finding->file,
                'line' => $finding->line,
                'severity' => $finding->severity,
                'category' => $finding->category,
                'body' => $finding->body,
                'comment_id' => null,
            ];
        }

        return $numbered;
    }

    /**
     * Fills in the GitHub comment id of each finding that became a line comment, so the
     * deep review can reply on its thread. A finding folded into the body keeps null.
     *
     * @param  list<PrReviewComment>  $records
     */
    private function storeFastCommentIds(PrReview $review, PlacedReviewComments $placed, array $records): void
    {
        $deepReview = $review->deep_review ?? [];
        foreach ($records as $position => $record) {
            $findingIndex = $placed->indexes[$position] ?? null;
            if ($findingIndex !== null && isset($deepReview['fast']['findings'][$findingIndex])) {
                $deepReview['fast']['findings'][$findingIndex]['comment_id'] = $record->github_comment_id;
            }
        }

        $review->update(['deep_review' => $deepReview]);
    }

    /**
     * @param  array<int, ReviewFinding>  $nitpicks
     * @param  array<int, ReviewFinding>  $outOfDiff
     * @param  array{blocking: int, should_fix: int, questions: int, nits: int}  $counts  the counts of the plain verdict
     */
    private function renderReviewBody(ParsedReview $parsed, array $nitpicks, array $outOfDiff, string $style, array $counts, bool $hasInlineComments): ReviewBodyParts
    {
        $isPlain = $style === 'plain';
        $verdict = match (true) {
            $isPlain => ReviewWording::verdict($counts['blocking'], $counts['should_fix'], $counts['questions'], $counts['nits'], $hasInlineComments),
            $parsed->findings === [] => 'LGTM',
            default => '',
        };
        $parts = [];

        if ($outOfDiff !== []) {
            $byFile = [];
            foreach ($outOfDiff as $f) {
                $byFile[$f->file][] = $f;
            }

            $blocks = [];
            foreach ($byFile as $file => $items) {
                $lines = array_map(
                    fn (ReviewFinding $f): string => $isPlain
                        ? "- `{$f->file}:{$f->line}` " . ReviewWording::lead($f->severity) . " {$f->body}"
                        : "- **[{$f->category} · " . strtoupper($f->severity) . "]** `{$f->file}:{$f->line}` — {$f->body}",
                    $items,
                );
                $blocks[] = implode("\n", $lines);
            }

            $parts[] = "## Findings outside the diff\n\nThese flag code that changed behavior indirectly or wasn't touched by this PR — they couldn't be inline-commented.\n\n" . implode("\n\n", $blocks);
        }

        if ($nitpicks !== []) {
            $nitsBody = collect($nitpicks)
                ->map(fn ($n) => "- **{$n->file}:{$n->line}** — _{$n->category}_: {$n->body}")
                ->implode("\n");

            $parts[] = "<details>\n<summary>Nitpicks (" . count($nitpicks) . ")</summary>\n\n" . $nitsBody . "\n</details>";
        }

        $parts[] = $this->reviewerNotesBlock($parsed);

        $parts[] = $this->reReviewFooter();

        return new ReviewBodyParts('', $verdict, '', implode("\n\n", $parts));
    }

    /**
     * Fallback renderer used when GitHub rejects the per-line comments
     * (typically because a finding's line isn't inside a diff hunk).
     * Inlines every finding into the review body so the feedback still
     * reaches the PR author, just without the native per-line threading.
     *
     * @param  array<int, ReviewFinding>  $findings  all findings (including consider)
     * @param  array<int, ReviewFinding>  $nitpicks  already-separated consider findings
     * @param  array{blocking: int, should_fix: int, questions: int, nits: int}  $counts  the counts of the plain verdict
     */
    private function renderReviewBodyWithInlineFindings(ParsedReview $parsed, array $findings, array $nitpicks, string $style, array $counts): ReviewBodyParts
    {
        $verdict = match (true) {
            $style === 'plain' => ReviewWording::verdict($counts['blocking'], $counts['should_fix'], $counts['questions'], $counts['nits'], false),
            $findings === [] => 'LGTM',
            default => '',
        };
        $parts = [];

        $grouped = ['must_fix' => [], 'should_fix' => []];
        foreach ($findings as $f) {
            if (isset($grouped[$f->severity])) {
                $grouped[$f->severity][] = $f;
            }
        }

        $sectionLabels = [
            'must_fix' => 'Must Fix',
            'should_fix' => 'Should Fix',
        ];

        foreach ($grouped as $severity => $items) {
            if ($items === []) {
                continue;
            }

            $lines = array_map(
                fn (ReviewFinding $f): string => "- **[{$f->category}]** `{$f->file}:{$f->line}` — {$f->body}",
                $items,
            );
            $parts[] = "## {$sectionLabels[$severity]}\n\n" . implode("\n", $lines);
        }

        if ($nitpicks !== []) {
            $nitsBody = collect($nitpicks)
                ->map(fn ($n) => "- **{$n->file}:{$n->line}** — _{$n->category}_: {$n->body}")
                ->implode("\n");

            $parts[] = "<details>\n<summary>Nitpicks (" . count($nitpicks) . ")</summary>\n\n" . $nitsBody . "\n</details>";
        }

        $parts[] = $this->reviewerNotesBlock($parsed);

        $parts[] = $this->reReviewFooter();

        return new ReviewBodyParts('', $verdict, '', implode("\n\n", $parts));
    }

    /**
     * The reviewer-facing notes are for the human doing the intent review,
     * not the author, so they render collapsed. The verdict stays in the
     * database for the dashboard and is not shown on the PR.
     */
    private function reviewerNotesBlock(ParsedReview $parsed): string
    {
        return "<details>\n<summary>For the reviewer</summary>\n\n" . trim($parsed->summary) . "\n</details>";
    }

    private function withSecondRoundHint(string $body, ParsedReview $parsed, Repository $repository): string
    {
        if ($parsed->findings === [] || $repository->approvalLevel() < 2) {
            return $body;
        }

        return $body . "\n\nWhen you have addressed these, resolve the threads or comment /yak check, and Yak will look again.";
    }

    private function reReviewFooter(): string
    {
        // The re-request-review endpoint is a POST action (dashboard button),
        // so a PR-body link can't hit it directly — send reviewers to the
        // review page instead, where the button is one click away.
        $url = TaskPageUrl::forGitHub($this->task);

        return $url === null ? '' : "---\n\n_Made an update? [Check again →]({$url})_";
    }

    private function handleError(string $message, ?TaskStop $stop = null): void
    {
        // Don't overwrite a task that's already terminal — see
        // RunYakJob::handleError() for the full reasoning.
        if ($this->taskIsTerminal($this->task->fresh()) || ($this->taskClaimed && $this->task->isTakenOver())) {
            return;
        }

        $this->task->update([
            'status' => TaskStatus::Failed,
            'error_log' => $message,
            'completed_at' => now(),
            'failure_kind' => $this->failureKind ?? ReviewFailureKind::classify($message, $stop),
            'resets_at' => $stop !== null && TaskStop::isUsageLimitStop($stop) ? $stop->resetsAt : null,
        ]);

        TaskLogger::log($this->task, 'Yak could not finish its check', TaskStop::failureLogLevel($stop), ['error' => $message]);
        app(ReviewCheck::class)->failed($this->task, $stop);

        $this->notifySourceOfFailure($message, $stop);
    }
}
