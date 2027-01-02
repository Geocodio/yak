<?php

namespace Tests\Support;

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\ParsedPriorFinding;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\ReviewFinding;
use App\DataTransferObjects\SandboxReference;
use App\Enums\TaskMode;
use App\Exceptions\PullRequestReviewRejected;
use App\Jobs\AddReviewGraphicsJob;
use App\Jobs\DismissYakApprovalJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\ReviewOutputParser;
use Closure;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Ai;
use Mockery;
use RuntimeException;
use Throwable;

/**
 * Pull request 42 of acme/widgets with a review task, a scripted sandbox and a GitHub double that
 * records what the review job does. Public properties are read when the job runs, so set them first.
 */
class ReviewJobWorld
{
    public const PATCH = "@@ -10,5 +10,5 @@\n ctx10\n ctx11\n+added 12\n ctx13\n ctx14";

    public Repository $repository;

    public YakTask $task;

    public FakeAgentRunner $agent;

    /** A null fast result is a retry that must not run the fast review. */
    public AgentRunResult|Throwable|null $fast;

    public AgentRunResult|Throwable|null $deep;

    /** @var list<array<string, mixed>> */
    public array $deepStream = [];

    /** @var list<array<string, mixed>> */
    public array $findings = [];

    public string $verdict = 'Approve with suggestions';

    /** @var list<ParsedPriorFinding> */
    public array $priorFindings = [];

    public ?string $risk = null;

    public ?Throwable $parseFails = null;

    /** @var array<int, array<string, mixed>>|Throwable */
    public array|Throwable $files = [['filename' => 'app/Foo.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => self::PATCH]];

    /** @var list<string> the head GitHub reports, one per lookup; the last one repeats */
    public array $liveHeads = ['abc123'];

    public bool $rejectLineComments = false;

    public ?Throwable $reviewPostFails = null;

    public bool $commentFails = false;

    public bool $replyFails = false;

    /** @var list<int> */
    public array $failDismiss = [];

    /** @var array<int, array<string, mixed>>|Throwable */
    public array|Throwable $threads = [];

    public bool $resolveWorks = true;

    public bool $statusEditWorks = true;

    public int|Throwable|null $checkRunId = 8800;

    public bool $checkUpdateWorks = true;

    public string $changed = "app/Foo.php\n";

    public string $numstat = "3\t1\tapp/Foo.php\x00";

    public string $fileAtHead = "app/Foo.php\n";

    /** A fragment of a sandbox command that fails. */
    public ?string $failingCommand = null;

    public ?Throwable $sandboxFails = null;

    /** @var list<string> */
    public array $commands = [];

    public int $sandboxesCreated = 0;

    public int $sandboxesDestroyed = 0;

    /** @var list<string> the server each sandbox was asked for */
    public array $servers = [];

    /** Runs with the server name while a sandbox is made. */
    public ?Closure $onCreate = null;

    /** Runs with the container and command; a non-null return is the answer of the command. */
    public ?Closure $onRun = null;

    public ?Closure $onDestroy = null;

    /** @var list<array<int, mixed>> [installation, repository, pr, body, event, comments, commit] */
    public array $reviews = [];

    /** @var list<string> */
    public array $comments = [];

    /** @var array<int, string> */
    public array $replies = [];

    /** @var list<array<int, mixed>> */
    public array $dismissals = [];

    /** @var list<string> replies and resolved threads in the order they happened */
    public array $events = [];

    /** @var list<array<int, mixed>> */
    public array $statusEdits = [];

    /** @var list<array<int, mixed>> */
    public array $checkCreates = [];

    /** @var list<array<int, mixed>> */
    public array $checkUpdates = [];

    /**
     * @param  array<string, mixed>  $repository
     * @param  array<string, mixed>  $context
     */
    public function __construct(array $repository = [], array $context = [])
    {
        config()->set('yak.channels.github.installation_id', 12345);
        config()->set('yak.sandbox.workspace_path', '/workspace');
        Queue::fake([AddReviewGraphicsJob::class, SendNotificationJob::class, DismissYakApprovalJob::class]);
        fakeYakFiles([]);

        $this->repository = Repository::factory()->create($repository + [
            'slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true,
            'default_branch' => 'main', 'ci_system' => 'none', 'is_active' => true,
        ]);
        $this->task = YakTask::factory()->create([
            'mode' => TaskMode::Review,
            'source' => 'github',
            'repo' => $this->repository->slug,
            'pr_url' => 'https://github.com/acme/widgets/pull/42',
            'external_id' => 'https://github.com/acme/widgets/pull/42',
            'branch_name' => 'feat/retry',
            'context' => json_encode($context + [
                'pr_number' => 42, 'head_sha' => 'abc123', 'base_sha' => 'def456', 'base_ref' => 'main',
                'author' => 'alice', 'title' => 'Retry', 'body' => 'Adds retry.', 'review_scope' => 'full', 'incremental_base_sha' => null,
            ]),
        ]);

        $this->agent = new FakeAgentRunner;
        $this->fast = self::result('s-fast');
        $this->deep = self::result('s-deep', self::deepReply());

        $this->bindSandbox();
        $this->bindParser();
        $this->bindGitHub();
    }

    public static function result(string $session, string $summary = 'Prose review.', bool $isError = false): AgentRunResult
    {
        return new AgentRunResult(sessionId: $session, resultSummary: $summary, costUsd: 0.25, numTurns: 4, durationMs: 1000, isError: $isError, rawOutput: '');
    }

    /**
     * @return array<string, mixed>
     */
    public static function finding(int $line = 12, string $severity = 'must_fix', string $body = 'Null check missing.', string $category = 'Correctness'): array
    {
        return ['file' => 'app/Foo.php', 'line' => $line, 'severity' => $severity, 'category' => $category, 'body' => $body];
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    public static function deepReply(array $candidate = []): string
    {
        return (string) json_encode([
            'version' => 1,
            'summary' => 'Checked the retry path.',
            'specialists' => [['name' => 'logic', 'run' => 1, 'candidates' => 1, 'note' => '']],
            'candidates' => [$candidate + [
                'source' => 'specialist', 'fast_finding' => null, 'raised_by' => ['logic#1'], 'file' => 'app/Foo.php', 'line' => 12,
                'severity' => 'must_fix', 'category' => 'Correctness', 'claim' => 'A retry runs the charge twice.',
                'failure_scenario' => 'Two workers pick up the same job.', 'outcome' => 'reproduced', 'evidence' => 'A test shows two charges.',
                'proof_command' => 'php artisan test --filter=ChargeTwiceTest', 'proof_output' => 'FAILED', 'suggestion' => null, 'question' => null,
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Level 2 approval in enforce mode on a pull request that only adds a docs file.
     */
    public function enforceApproval(): static
    {
        config(['ai.providers.anthropic.key' => 'sk-ant-test']);
        $answer = ['touched_concerns' => [], 'change_kind' => 'no_runtime_change', 'is_uncertain' => false];
        Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);
        fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
        $this->repository->setApproval(2, 'enforce', null);
        $this->files = [['filename' => 'docs/guide.md', 'status' => 'added', 'additions' => 1, 'deletions' => 0, 'patch' => "@@ -0,0 +1 @@\n+Docs"]];
        $this->changed = "docs/guide.md\n";
        $this->verdict = 'Approve';
        $this->risk = 'low';

        return $this;
    }

    public function job(): RunYakReviewJob
    {
        $this->agent = new FakeAgentRunner;
        foreach (['fast' => $this->fast, 'deep' => $this->deep] as $pass => $outcome) {
            if ($outcome instanceof Throwable) {
                $this->agent->queueException($outcome);
            } elseif ($outcome !== null) {
                $this->agent->queueResult($outcome, $pass === 'deep' ? $this->deepStream : []);
            }
        }

        return new RunYakReviewJob($this->task);
    }

    /** One try of the job, as the queue starts it: a new job object on the task as it is stored. */
    public function attempt(?AgentRunner $agent = null): RunYakReviewJob
    {
        $this->job();
        $job = new RunYakReviewJob($this->task->fresh());
        $job->withFakeQueueInteractions();
        $job->handle($agent ?? $this->agent);

        return $job;
    }

    public function run(): void
    {
        $this->job()->handle($this->agent);
    }

    public function review(): PrReview
    {
        return PrReview::where('yak_task_id', $this->task->id)->sole();
    }

    /**
     * A review an earlier task posted on the same pull request.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function earlierReview(array $attributes = []): PrReview
    {
        return PrReview::factory()->create($attributes + [
            'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => $this->repository->slug, 'pr_url' => $this->task->pr_url])->id,
            'repo' => $this->repository->slug, 'pr_number' => 42, 'pr_url' => $this->task->pr_url,
            'github_review_id' => 1234, 'commit_sha_reviewed' => 'older',
        ]);
    }

    /**
     * The first review of this task as an earlier attempt of the job left it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function postedReview(array $attributes = []): PrReview
    {
        return PrReview::factory()->create($attributes + [
            'yak_task_id' => $this->task->id, 'repo' => $this->repository->slug, 'pr_number' => 42,
            'pr_url' => $this->task->pr_url, 'commit_sha_reviewed' => 'abc123', 'github_review_id' => 7001,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function pendingPlan(): array
    {
        return [
            'status' => 'pending', 'should_run' => true, 'is_critical' => false,
            'reasons' => [['code' => 'must_fix', 'text' => 'the first review found a problem that blocks the merge']],
            'specialists' => [['name' => 'logic', 'model' => 'fable', 'runs' => 1, 'file_orders' => [['app/Foo.php']]]],
            'optional_specialists' => [],
            'fast' => ['findings' => [], 'summary' => 'Adds retry.', 'decision' => ['event' => 'COMMENT']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return (array) json_decode((string) $this->task->fresh()?->context, true);
    }

    private function bindSandbox(): void
    {
        $sandbox = Mockery::mock(IncusSandboxManager::class)->shouldIgnoreMissing();
        $sandbox->shouldReceive('create')->andReturnUsing(function (YakTask $task, Repository $repository, ?bool $isLimited, string $server = 'local'): string {
            $this->servers[] = $server;
            $this->onCreate?->__invoke($server);
            if ($this->sandboxFails !== null) {
                throw $this->sandboxFails;
            }
            $this->sandboxesCreated++;

            return (string) new SandboxReference($server, 'yak-task-' . $this->task->id);
        });
        $sandbox->shouldReceive('containerName')->andReturnUsing(fn (YakTask $task): string => (string) new SandboxReference($task->sandbox_host ?: SandboxReference::LOCAL, 'yak-task-' . $task->id));
        $sandbox->shouldReceive('run')->andReturnUsing(function (string $container, string $command) {
            $this->commands[] = $command;
            $answer = $this->onRun?->__invoke($container, $command);

            return match (true) {
                $answer !== null => $answer,
                $this->failingCommand !== null && str_contains($command, $this->failingCommand) => Process::result(errorOutput: 'fatal', exitCode: 1),
                str_contains($command, '--numstat') => Process::result(output: $this->numstat),
                str_contains($command, 'git show') => Process::result(output: $this->fileAtHead),
                default => Process::result(output: $this->changed),
            };
        });
        $sandbox->shouldReceive('destroy')->andReturnUsing(function (): void {
            $this->sandboxesDestroyed++;
            $this->onDestroy?->__invoke();
        });
        app()->instance(IncusSandboxManager::class, $sandbox);
    }

    private function bindParser(): void
    {
        $parser = Mockery::mock(ReviewOutputParser::class);
        $parser->shouldReceive('parse')->andReturnUsing(fn (): ParsedReview => $this->parseFails !== null ? throw $this->parseFails : new ParsedReview(
            summary: 'Adds retry.',
            verdict: $this->verdict,
            verdictDetail: 'ok',
            findings: array_map(ReviewFinding::fromArray(...), $this->findings),
            priorFindings: $this->priorFindings,
            risk: $this->risk ?? 'unknown',
        ));
        app()->instance(ReviewOutputParser::class, $parser);
    }

    private function bindGitHub(): void
    {
        $github = Mockery::mock(GitHubAppService::class);
        $github->shouldReceive('getInstallationToken')->andReturn('tok');
        $github->shouldReceive('listPullRequestFilesOrFail')->andReturnUsing(fn () => $this->files instanceof Throwable ? throw $this->files : $this->files);
        $github->shouldReceive('listPullRequestCommits')->andReturn([]);
        $github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
        $github->shouldReceive('hasRequiredStatusChecks')->andReturn(true);
        $github->shouldReceive('getPullRequestOrFail')->andReturnUsing(function (): array {
            $head = count($this->liveHeads) > 1 ? array_shift($this->liveHeads) : $this->liveHeads[0];

            return [
                'state' => 'open', 'draft' => false, 'changed_files' => 1, 'commits' => 0, 'user' => ['login' => 'alice'],
                'head' => ['sha' => $head, 'repo' => ['full_name' => 'acme/widgets']],
                'base' => ['sha' => 'def456', 'ref' => 'main', 'repo' => ['full_name' => 'acme/widgets']],
            ];
        });
        $github->shouldReceive('createPullRequestReview')->andReturnUsing(function (mixed ...$arguments): array {
            $this->reviews[] = $arguments;
            if ($this->reviewPostFails !== null) {
                throw $this->reviewPostFails;
            }
            if ($this->rejectLineComments && $arguments[5] !== []) {
                throw new PullRequestReviewRejected('GitHub rejected line comments (422)');
            }

            return ['id' => 7000 + count($this->reviews)];
        });
        $github->shouldReceive('listReviewComments')->andReturnUsing(fn (int $installation, string $repository, int $pr, int $reviewId): array => [
            ['id' => $reviewId + 100, 'path' => 'app/Foo.php', 'line' => 12, 'body' => 'comment'],
        ]);
        $github->shouldReceive('commentOnPullRequest')->andReturnUsing(function (int $installation, string $repository, int $pr, string $body): bool {
            if ($this->commentFails) {
                throw new RuntimeException('GitHub is down');
            }
            $this->comments[] = $body;

            return true;
        });
        $github->shouldReceive('replyToReviewComment')->andReturnUsing(function (int $installation, string $repository, int $pr, int $commentId, string $body): array {
            if ($this->replyFails) {
                throw new RuntimeException('GitHub is down');
            }
            $this->replies[$commentId] = $body;
            $this->events[] = "reply {$commentId}";

            return ['id' => 70000 + $commentId];
        });
        $github->shouldReceive('dismissPullRequestReviewOrFail')->andReturnUsing(function (mixed ...$arguments): void {
            if (in_array($arguments[3], $this->failDismiss, true)) {
                throw new RuntimeException('GitHub answered 422');
            }
            $this->dismissals[] = $arguments;
        });
        $github->shouldReceive('listReviewThreads')->andReturnUsing(fn () => $this->threads instanceof Throwable ? throw $this->threads : $this->threads);
        $github->shouldReceive('resolveReviewThreadsOf')->passthru();
        $github->shouldReceive('resolveReviewThread')->andReturnUsing(function (int $installation, string $threadId): bool {
            $this->events[] = "resolve {$threadId}";

            return $this->resolveWorks;
        });
        $github->shouldReceive('updatePullRequestReview')->andReturnUsing(function (mixed ...$arguments): bool {
            $this->statusEdits[] = $arguments;

            return $this->statusEditWorks;
        });
        $github->shouldReceive('createCheckRun')->andReturnUsing(function (mixed ...$arguments): ?int {
            $this->checkCreates[] = $arguments;

            return $this->checkRunId instanceof Throwable ? throw $this->checkRunId : $this->checkRunId;
        });
        $github->shouldReceive('updateCheckRun')->andReturnUsing(function (mixed ...$arguments): bool {
            $this->checkUpdates[] = $arguments;

            return $this->checkUpdateWorks;
        });
        app()->instance(GitHubAppService::class, $github);
    }
}
