<?php

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\HostReading;
use App\DataTransferObjects\ParsedPriorFinding;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\ReviewFinding;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TaskStop;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\ClaudeAuthException;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\SandboxServerUnreachable;
use App\Http\Resources\PrReviewPipelineData;
use App\Jobs\AddReviewGraphicsJob;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Middleware\WaitsForReviewPlace;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\ClaudeAccountUsageSample;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeepReview\DeepReviewPlanner;
use App\Services\DeepReview\DeepReviewPrompts;
use App\Services\DeepReview\DeepReviewPublisher;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\DeepReview\FirstReviewStatus;
use App\Services\DeepReview\ReviewCheck;
use App\Services\IncusSandboxManager;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewBodyParts;
use App\Services\ReviewGraphics\ReviewItem;
use App\Services\ReviewOutputParser;
use App\Services\Sandboxes\RunnerFault;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Support\TaskPageUrl;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job as QueuedJob;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Ai\Ai;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\FakeAgentRunner;

const DEEP_JOB_PATCH = "@@ -10,5 +10,5 @@\n ctx10\n ctx11\n+added 12\n ctx13\n ctx14";

/**
 * A valid deep result with one specialist finding that the fast review did not have.
 */
function deepJobResultJson(): string
{
    return json_encode([
        'version' => 1,
        'summary' => 'Checked the retry path.',
        'specialists' => [['name' => 'logic', 'run' => 1, 'candidates' => 1, 'note' => '']],
        'candidates' => [[
            'source' => 'specialist',
            'fast_finding' => null,
            'raised_by' => ['logic#1'],
            'file' => 'app/Foo.php',
            'line' => 12,
            'severity' => 'must_fix',
            'category' => 'Correctness',
            'claim' => 'A retry runs the charge twice.',
            'failure_scenario' => 'Two workers pick up the same job.',
            'outcome' => 'reproduced',
            'evidence' => 'A test shows two charges.',
            'proof_command' => 'php artisan test --filter=ChargeTwiceTest',
            'proof_output' => 'FAILED',
            'suggestion' => null,
            'question' => null,
        ]],
    ], JSON_THROW_ON_ERROR);
}

function deepJobAgentResult(string $session, bool $isError = false, string $summary = 'Prose review.'): AgentRunResult
{
    return new AgentRunResult(
        sessionId: $session,
        resultSummary: $summary,
        costUsd: 0.25,
        numTurns: 4,
        durationMs: 1000,
        isError: $isError,
        rawOutput: '',
    );
}

/**
 * Builds a deep-enabled repository, a review task, a sandbox that answers by command, and a
 * GitHub double that records what is posted.
 *
 * @param  array<string, mixed>  $options
 * @return array{task: YakTask, repository: Repository, agent: FakeAgentRunner, state: stdClass}
 */
function deepJobSetup(array $options = []): array
{
    $options += [
        'deepEnabled' => true,
        'enforce' => false,
        'numstat' => "3\t1\tapp/Foo.php\x00",
        'reply' => deepJobResultJson(),
        'findings' => [['file' => 'app/Foo.php', 'line' => 12, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Null check missing.']],
        'deepAgent' => null,
        'deepStreamLines' => [],
        'queueDeep' => true,
        'metadata' => [],
        'concerns' => false,
        'failDismiss' => [],
        'verdict' => 'Approve with suggestions',
        'style' => 'labels',
        'statusEditWorks' => true,
        'checkRunId' => 8800,
        'checkUpdateWorks' => true,
        'rejectLineComments' => false,
        'onCreate' => null,
        'onRun' => null,
        'onDestroy' => null,
    ];

    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.sandbox.workspace_path', '/workspace');
    // The graphics job has its own tests; here it is only queued.
    Queue::fake([AddReviewGraphicsJob::class]);
    fakeYakFiles($options['concerns'] ? ['risk-profile.yml' => concernsYaml()] : []);
    if ($options['concerns']) {
        $answer = ['touched_concerns' => [], 'change_kind' => 'no_runtime_change', 'is_uncertain' => false];
        Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);
    }

    $repository = Repository::factory()->create([
        'slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true,
        'default_branch' => 'main', 'ci_system' => 'none', 'is_active' => true,
        'pr_review_deep_enabled' => $options['deepEnabled'], 'pr_review_comment_style' => $options['style'],
    ]);
    if ($options['enforce']) {
        $repository->setApproval(2, 'enforce', null);
    }

    $task = YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => $repository->slug,
        'pr_url' => 'https://github.com/acme/widgets/pull/42',
        'external_id' => 'https://github.com/acme/widgets/pull/42',

        'context' => json_encode($options['metadata'] + [
            'pr_number' => 42, 'head_sha' => 'abc123', 'base_sha' => 'def456', 'base_ref' => 'main',
            'author' => 'alice', 'title' => 'Retry', 'body' => 'Adds retry.', 'review_scope' => 'full', 'incremental_base_sha' => null,
        ]),
    ]);

    $state = new stdClass;
    $state->commands = [];
    $state->servers = [];
    $state->reviews = [];
    $state->comments = [];
    $state->replies = [];
    $state->dismissed = [];
    $state->statusEdits = [];
    $state->checkCreates = [];
    $state->checkUpdates = [];

    $sandbox = mock(IncusSandboxManager::class)->shouldIgnoreMissing();
    $sandbox->shouldReceive('create')->andReturnUsing(function (YakTask $created, Repository $repository, ?bool $isLimited, string $server = 'local') use ($state, $options, $task): string {
        $state->servers[] = $server;
        $options['onCreate']?->__invoke($server);

        return (string) new SandboxReference($server, 'yak-task-' . $task->id);
    });
    $sandbox->shouldReceive('containerName')->andReturnUsing(fn (YakTask $named): string => (string) new SandboxReference($named->sandbox_host ?: SandboxReference::LOCAL, 'yak-task-' . $named->id));
    $sandbox->shouldReceive('run')->andReturnUsing(function (string $container, string $command) use ($state, $options) {
        $state->commands[] = $command;
        $answer = $options['onRun']?->__invoke($container, $command);

        return match (true) {
            $answer !== null => $answer,
            str_contains($command, '--numstat') => Process::result(output: $options['numstat']),
            default => Process::result(output: "app/Foo.php\n"),
        };
    });
    $sandbox->shouldReceive('destroy')->andReturnUsing(function () use ($state, $options) {
        $state->destroyed = true;
        $options['onDestroy']?->__invoke();
    });
    app()->instance(IncusSandboxManager::class, $sandbox);

    $agent = (new FakeAgentRunner)->queueResult(deepJobAgentResult('s-fast'));
    $options['deepAgent'] ??= deepJobAgentResult('s-deep', summary: $options['reply']);
    if ($options['queueDeep']) {
        $options['deepAgent'] instanceof Throwable
            ? $agent->queueException($options['deepAgent'])
            : $agent->queueResult($options['deepAgent'], $options['deepStreamLines']);
    }

    fakeReviewParser(findings: $options['findings'], summary: 'Adds retry.', verdict: $options['verdict']);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getInstallationToken')->andReturn('tok');
    $github->shouldReceive('listPullRequestFilesOrFail')->andReturn([['filename' => 'app/Foo.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => DEEP_JOB_PATCH]]);
    $github->shouldReceive('listPullRequestCommits')->andReturn([]);
    $github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    $github->shouldReceive('hasRequiredStatusChecks')->andReturn(true);
    $github->shouldReceive('getPullRequestOrFail')->andReturn([
        'state' => 'open', 'draft' => false, 'changed_files' => 1, 'commits' => 0, 'user' => ['login' => 'alice'],
        'head' => ['sha' => 'abc123', 'repo' => ['full_name' => 'acme/widgets']],
        'base' => ['sha' => 'def456', 'ref' => 'main', 'repo' => ['full_name' => 'acme/widgets']],
    ]);
    $github->shouldReceive('createPullRequestReview')->andReturnUsing(function (...$arguments) use ($state, $options) {
        $state->reviews[] = $arguments;
        if ($options['rejectLineComments'] && $arguments[5] !== []) {
            throw new RuntimeException('GitHub rejected line comments (422)');
        }

        return ['id' => 7000 + count($state->reviews)];
    });
    $github->shouldReceive('listReviewComments')->andReturnUsing(fn (int $installationId, string $repo, int $pr, int $reviewId) => [
        ['id' => $reviewId + 100, 'path' => 'app/Foo.php', 'line' => 12, 'body' => 'comment'],
    ]);
    $github->shouldReceive('commentOnPullRequest')->andReturnUsing(function (int $installationId, string $repo, int $pr, string $body) use ($state) {
        $state->comments[] = $body;

        return true;
    });
    $github->shouldReceive('replyToReviewComment')->andReturnUsing(function (...$arguments) use ($state) {
        $state->replies[] = $arguments;

        return ['id' => 5000];
    });
    $github->shouldReceive('dismissPullRequestReviewOrFail')->andReturnUsing(function (int $installationId, string $repo, int $pr, int $reviewId) use ($state, $options) {
        if (in_array($reviewId, $options['failDismiss'], true)) {
            throw new RuntimeException('GitHub answered 422');
        }
        $state->dismissed[] = $reviewId;
    });
    $github->shouldReceive('updatePullRequestReview')->andReturnUsing(function (...$arguments) use ($state, $options) {
        $state->statusEdits[] = $arguments;

        return $options['statusEditWorks'];
    });
    $github->shouldReceive('createCheckRun')->andReturnUsing(function (...$arguments) use ($state, $options) {
        $state->checkCreates[] = $arguments;
        if ($options['checkRunId'] === 'throw') {
            throw new RuntimeException('GitHub is down');
        }

        return $options['checkRunId'];
    });
    $github->shouldReceive('updateCheckRun')->andReturnUsing(function (...$arguments) use ($state, $options) {
        $state->checkUpdates[] = $arguments;

        return $options['checkUpdateWorks'];
    });
    app()->instance(GitHubAppService::class, $github);

    return ['task' => $task, 'repository' => $repository, 'agent' => $agent, 'state' => $state];
}

/**
 * Stores the deep review's graphics state that the publisher handed to the queued graphics job, as that job does.
 */
function deepJobStoreDeepGraphics(PrReview $review): PrReview
{
    $job = Queue::pushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->prReviewId === $review->id && $job->which === 'deep')->sole();
    $review->update(['graphics' => [...($review->graphics ?? []), 'deep' => $job->state]]);

    return $review->fresh();
}

function deepJobRun(array $setup): void
{
    (new RunYakReviewJob($setup['task']))->handle($setup['agent']);
}

it('runs the deep pass after the fast review on a deep-enabled repository with a must_fix', function () {
    $setup = deepJobSetup();

    deepJobRun($setup);

    $task = $setup['task']->fresh();
    $review = PrReview::where('yak_task_id', $task->id)->sole();

    expect($setup['agent']->calls)->toHaveCount(2)
        ->and($setup['agent']->calls[0]->agents)->toBe([])
        ->and($setup['agent']->calls[1]->agents)->not->toBe([])
        ->and($setup['agent']->calls[1]->model)->toBe(config('yak.pr_review.deep.lead_model'))
        ->and($setup['agent']->calls[1]->resumeSessionId)->toBeNull()
        ->and($setup['state']->reviews)->toHaveCount(2)
        ->and($review->deep_review['status'])->toBe('done')
        ->and($review->github_review_id)->toBe(7002)
        ->and($review->deep_review['fast_github_review_id'])->toBe(7001)
        ->and(PrReview::where('yak_task_id', $task->id)->count())->toBe(1)
        ->and(PrReviewCandidate::where('pr_review_id', $review->id)->count())->toBe(1)
        ->and(TaskRun::where('yak_task_id', $task->id)->where('kind', TaskRunKind::ReviewDeep)->count())->toBe(1)
        ->and(TaskRun::where('yak_task_id', $task->id)->where('kind', TaskRunKind::Review)->count())->toBe(1)
        ->and($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toEndWith(', deep review done')
        ->and($task->session_id)->toBe('s-fast')
        ->and((float) $task->cost_usd)->toBe(0.5);
});

it('stores the lead and its specialists on the pipeline while the deep run streams', function () {
    $lines = [];
    foreach (file(base_path('tests/Fixtures/deep-review/specialists-stream.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $raw) {
        $line = json_decode($raw, true);
        if (! isset($line['fixture'])) {
            $lines[] = $line;
        }
    }
    $lines[] = ['type' => 'assistant', 'message' => ['id' => 'm-merge', 'model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 1, 'output_tokens' => 9], 'content' => [['type' => 'text', 'text' => 'Merging.']]]];
    $setup = deepJobSetup(['deepStreamLines' => $lines]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $deep = $review->pipeline['deep'];

    expect(TaskRun::where('yak_task_id', $setup['task']->id)->where('kind', TaskRunKind::ReviewDeep)->sole()->part_usage)
        ->toBe(['merge' => ['claude-opus-5-5' => ['input' => 1, 'output' => 9, 'cache_read' => 0, 'cache_creation' => 0]]]);

    expect($deep['state'])->toBe('done')
        ->and($deep['finished_at'])->not->toBeNull()
        ->and($deep['cost_usd'])->toBe(0.25)
        ->and($deep['lead']['model'])->toBe(config('yak.pr_review.deep.lead_model'))
        ->and($deep['lead']['steps'])->toBe(5)
        ->and(array_column($deep['agents'], 'state', 'id'))->toBe(['toolu_logic_1' => 'done', 'toolu_logic_2' => 'failed', 'toolu_tests_1' => 'done'])
        ->and($review->pipeline['first'])->not->toBeNull();
});

it('records the diff size on the fast run when deep review is available', function () {
    $setup = deepJobSetup(['numstat' => "10\t2\tapp/Foo.php\x00-\t-\tpublic/logo.png\x005\t5\tvendor/lib.php\x00"]);
    config()->set('yak.pr_review.default_path_excludes', ['vendor/**']);

    deepJobRun($setup);

    $run = TaskRun::where('yak_task_id', $setup['task']->id)->where('kind', TaskRunKind::Review)->sole();

    expect($run->lines_added)->toBe(10)
        ->and($run->lines_removed)->toBe(2)
        ->and($run->files_changed)->toBe(2)
        ->and($run->commits)->toBe(0);
});

it('holds a fast approval as COMMENT and says a deep review is running', function () {
    $setup = deepJobSetup(['enforce' => true, 'concerns' => true, 'verdict' => 'Approve', 'findings' => [], 'numstat' => "1500\t0\tapp/Foo.php\x003000\t0\ttests/FooTest.php\x00", 'queueDeep' => false]);
    $setup['agent']->queueException(new RuntimeException('stop here'));

    deepJobRun($setup);

    [, , , $body, $event] = $setup['state']->reviews[0];
    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($event)->toBe('COMMENT')
        ->and($review->pipeline['decision']['changed_lines'])->toBe(1500)
        ->and($body)->toStartWith('**A deep review is running.** It runs because the change is large')
        ->and($body)->toContain('Yak will add a second review with sandbox-checked findings.')
        ->and($body)->toContain('Decision: COMMENT.')
        ->and($body)->toContain('A deep review is still running.')
        ->and($review->deep_review['fast']['decision']['candidate'])->toBe('COMMENT');
});

it('keeps a fast request for changes and says a deep review is running', function () {
    $setup = deepJobSetup(['enforce' => true, 'queueDeep' => false]);
    $setup['agent']->queueException(new RuntimeException('stop here'));

    deepJobRun($setup);

    [, , , $body, $event] = $setup['state']->reviews[0];
    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($event)->toBe('REQUEST_CHANGES')
        ->and($body)->toStartWith('**A deep review is running.** It runs because the first review found a problem that blocks the merge.')
        ->and($body)->toContain('Decision: REQUEST_CHANGES.')
        ->and($body)->not->toContain('A deep review is still running.')
        ->and($review->deep_review['fast']['decision']['event'])->toBe('REQUEST_CHANGES');
});

it('holds an approval when the deep review cannot be planned', function () {
    $setup = deepJobSetup(['enforce' => true, 'concerns' => true, 'verdict' => 'Approve', 'findings' => [], 'queueDeep' => false]);
    $planner = mock(DeepReviewPlanner::class);
    $planner->shouldReceive('plan')->andThrow(new RuntimeException('classifier down'));
    app()->instance(DeepReviewPlanner::class, $planner);

    deepJobRun($setup);

    [, , , $body, $event] = $setup['state']->reviews[0];
    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($event)->toBe('COMMENT')
        ->and($body)->toContain('Decision: COMMENT.')->toContain('The deep review could not be planned. Approval is held.')
        ->and($body)->not->toContain('deep review is running')
        ->and($review->risk_assessment['candidate'])->toBe('COMMENT')
        ->and($review->risk_assessment['reasons'])->toContain('The deep review could not be planned. Approval is held.')
        ->and($review->deep_review)->toBeNull();
});

it('keeps a request for changes when the deep review cannot be planned', function () {
    $setup = deepJobSetup(['enforce' => true, 'queueDeep' => false]);
    $planner = mock(DeepReviewPlanner::class);
    $planner->shouldReceive('plan')->andThrow(new RuntimeException('classifier down'));
    app()->instance(DeepReviewPlanner::class, $planner);

    deepJobRun($setup);

    expect($setup['state']->reviews[0][4])->toBe('REQUEST_CHANGES');
});

it('posts the normal fast review when the planner throws', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $planner = mock(DeepReviewPlanner::class);
    $planner->shouldReceive('plan')->andThrow(new RuntimeException('classifier down'));
    app()->instance(DeepReviewPlanner::class, $planner);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($setup['agent']->calls)->toHaveCount(1)
        ->and($setup['state']->reviews)->toHaveCount(1)
        ->and($setup['state']->reviews[0][3])->not->toContain('deep review')
        ->and($review->deep_review)->toBeNull()
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('stores the plan, the numbered fast findings and their comment ids before the deep run', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $setup['agent']->queueException(new RuntimeException('stop here'));

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($review->deep_review['fast']['findings'])->toBe([[
        'number' => 1, 'file' => 'app/Foo.php', 'line' => 12, 'severity' => 'must_fix',
        'category' => 'Correctness', 'body' => 'Null check missing.', 'comment_id' => 7101,
    ]])
        ->and($review->deep_review['fast']['summary'])->toBe('Adds retry.')
        ->and($review->deep_review['reasons'][0]['code'])->toBe('must_fix');
});

it('does not plan or run a deep pass when the repository has it off', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($setup['agent']->calls)->toHaveCount(1)
        ->and(array_filter($setup['state']->commands, fn (string $command): bool => str_contains($command, 'numstat')))->toBe([])
        ->and($setup['state']->reviews)->toHaveCount(1)
        ->and($setup['state']->reviews[0][3])->not->toContain('deep review')
        ->and($review->deep_review)->toBeNull()
        ->and($setup['task']->fresh()->result_summary)->not->toContain('deep review')
        ->and(TaskRun::where('kind', TaskRunKind::ReviewDeep)->count())->toBe(0);
});

it('does not run a deep pass when no trigger fires', function () {
    $setup = deepJobSetup(['findings' => [], 'queueDeep' => false]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($setup['agent']->calls)->toHaveCount(1)
        ->and($setup['state']->reviews)->toHaveCount(1)
        ->and($review->deep_review)->toBeNull()
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('runs the deep pass when the fast agent output ends with a bare yes', function () {
    $setup = deepJobSetup(['findings' => []]);
    $setup['agent'] = (new FakeAgentRunner)
        ->queueResult(deepJobAgentResult('s-fast', summary: "Looks fine.\n\n## Deep review\nyes"))
        ->queueResult(deepJobAgentResult('s-deep', summary: deepJobResultJson()));

    deepJobRun($setup);

    expect($setup['agent']->calls)->toHaveCount(2)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['reasons'][0]['code'])->toBe('fast_pass_asked');
});

it('resets the workspace and writes the diff before the deep run', function () {
    $setup = deepJobSetup();

    deepJobRun($setup);

    $commands = array_values($setup['state']->commands);
    $reset = array_search(true, array_map(fn (string $command): bool => str_contains($command, 'git reset --hard') && str_contains($command, 'git clean -fd'), $commands), true);
    $diff = array_search(true, array_map(fn (string $command): bool => str_contains($command, DeepReviewPrompts::DIFF_PATH), $commands), true);

    expect($reset)->not->toBeFalse()
        ->and($diff)->toBeGreaterThan($reset)
        ->and($commands[$reset])->toContain("git reset --hard 'abc123'")
        ->and($commands[$diff])->toContain('mkdir -p')
        ->and($commands[$diff])->toContain("git diff 'def456'...'abc123' -- '.' ':(exclude,glob)vendor/**'")
        ->and($commands[$diff])->toContain("':(exclude,glob)*.min.js' ':(exclude,glob)**/*.min.js'")
        ->and($commands[$diff])->toContain("> '" . DeepReviewPrompts::DIFF_PATH . "'");
});

it('a failed deep agent run leaves the fast review, marks the plan failed, comments on the PR and the task succeeds', function () {
    $setup = deepJobSetup(['deepAgent' => AgentRunResult::failure('boom: internal detail', '')]);

    deepJobRun($setup);

    $task = $setup['task']->fresh();
    $review = PrReview::where('yak_task_id', $task->id)->sole();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toEndWith(', deep review failed')
        ->and($setup['state']->reviews)->toHaveCount(1)
        ->and($review->github_review_id)->toBe(7001)
        ->and($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['failure'])->toBe('The agent run failed.')
        ->and($setup['state']->comments)->toHaveCount(1)
        ->and($setup['state']->comments[0])->toContain('The deep review did not finish.')
        ->and($setup['state']->comments[0])->not->toContain('internal detail')
        ->and(TaskRun::where('kind', TaskRunKind::ReviewDeep)->sole()->finished_at)->not->toBeNull();
});

it('names a timed out deep run in the failure reason', function () {
    $setup = deepJobSetup(['deepAgent' => AgentRunResult::failure('The agent run timed out after 600 seconds', '{}')]);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['failure'])->toBe('The agent run timed out.');
});

it('logs a deep run stopped by the Claude usage limit as info, not as an error', function () {
    $stop = TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit');
    $setup = deepJobSetup(['deepAgent' => AgentRunResult::classifiedFailure($stop, 'usage_limit')]);

    deepJobRun($setup);

    $levels = TaskLog::where('yak_task_id', $setup['task']->id)->where('message', 'like', 'Deep review%failed')->pluck('level')->unique()->all();
    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['failure'])->toBe("Yak's Claude account hit its usage limit, so Yak stopped before finishing.")
        ->and($levels)->toBe(['info']);
});

it('says on the pull request check that an account stopped the review', function (bool $isDeep) {
    $stop = AgentRunResult::classifiedFailure(TaskStop::claudeAccountUnavailable(false, '', now()->addHours(2)->toImmutable()), 'usage_limit');
    $setup = deepJobSetup(['deepAgent' => $stop]);

    if (! $isDeep) {
        $setup['agent'] = (new FakeAgentRunner)->queueResult($stop);
    }

    deepJobRun($setup);

    $last = end($setup['state']->checkUpdates);
    expect($last[3]['conclusion'])->toBe('neutral')
        ->and($last[3]['output']['title'])->toStartWith('Stopped at a usage limit, resets ');
})->with(['deep review' => true, 'first review' => false]);

it('marks the plan failed when the deep reply holds no result', function () {
    $setup = deepJobSetup(['reply' => 'I could not finish.']);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['failure'])->toBe('The deep review did not return a valid result.')
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('an invalid result marks the plan failed', function () {
    $setup = deepJobSetup(['reply' => '{"version": 9}']);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['failure'])->toBe('The deep review did not return a valid result.')
        ->and($setup['state']->comments)->toHaveCount(1)
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('a failure to post the failure comment does not fail the task', function () {
    $setup = deepJobSetup(['reply' => 'nothing']);
    app(GitHubAppService::class)->shouldReceive('commentOnPullRequest')->andThrow(new RuntimeException('github down'));

    deepJobRun($setup);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('failed');
});

it('a Claude auth error in the deep run does not fail the task', function () {
    $setup = deepJobSetup(['deepAgent' => new ClaudeAuthException('token expired')]);

    deepJobRun($setup);

    $task = $setup['task']->fresh();
    $review = PrReview::where('yak_task_id', $task->id)->sole();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->error_log)->toBeNull()
        ->and($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['failure'])->toBe('Claude could not sign in.');
});

it('releases the job and keeps the plan pending when no account slot is free for the deep run', function () {
    $setup = deepJobSetup(['deepAgent' => new AccountSlotUnavailable('busy')]);
    $job = new RunYakReviewJob($setup['task']);
    $job->withFakeQueueInteractions();

    $job->handle($setup['agent']);

    $task = $setup['task']->fresh();
    $review = PrReview::where('yak_task_id', $task->id)->sole();

    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($review->deep_review['status'])->toBe('pending')
        ->and($review->pipeline)->not->toHaveKey('deep')
        ->and($review->pipeline)->toHaveKey('first')
        ->and($setup['state']->comments)->toBe([])
        ->and($setup['state']->destroyed ?? false)->toBeTrue();
    $job->assertReleased(30);
});

function deepJobAccountAt(float $utilisation, ?CarbonImmutable $resetsAt = null): ClaudeAccount
{
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Shared', 'is_default' => true]);
    ClaudeAccountUsageSample::factory()->for($account)->fiveHour()->create([
        'utilisation' => $utilisation,
        'resets_at' => $resetsAt ?? CarbonImmutable::now()->addHours(2),
    ]);

    return $account;
}

it('holds the deep run until the 5-hour window resets when the account is near its limit', function () {
    $this->freezeTime();
    deepJobAccountAt(0.86, CarbonImmutable::now()->addHours(2));
    $setup = deepJobSetup();
    $job = new RunYakReviewJob($setup['task']);
    $job->withFakeQueueInteractions();

    $job->handle($setup['agent']);

    $task = $setup['task']->fresh();
    $review = PrReview::where('yak_task_id', $task->id)->sole();
    $held = $review->deep_review['held'];

    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($setup['agent']->calls)->toHaveCount(1)
        ->and($review->deep_review['status'])->toBe('pending')
        ->and($held['account'])->toBe('Shared')
        ->and($held['percent'])->toBe(86)
        ->and(CarbonImmutable::parse($held['until'])->between(now()->addHours(2)->addMinute(), now()->addHours(2)->addMinutes(10)))->toBeTrue()
        ->and(TaskRun::where('yak_task_id', $task->id)->where('kind', TaskRunKind::ReviewDeep)->exists())->toBeFalse()
        ->and(TaskLog::where('yak_task_id', $task->id)->where('level', 'warning')->latest('id')->value('message'))
        ->toContain('Deep review waits: Claude account Shared is at 86% of its 5-hour limit')
        ->and(PrReviewPipelineData::for($task->fresh(), $review)['lead']['held'])->toBe($held);
    $job->assertReleased((int) ceil(now()->diffInSeconds(CarbonImmutable::parse($held['until']))));
});

it('keeps the name and the usage of a routed personal account out of the review page and the log', function () {
    $personal = ClaudeAccount::factory()->for(User::factory()->create(['name' => 'Jane Cooper']), 'owner')->create(['name' => 'Secret side project']);
    ClaudeAccountUsageSample::factory()->for($personal)->fiveHour()->create(['utilisation' => 0.86, 'resets_at' => now()->addHours(2)]);
    ClaudeAccountRoute::factory()->create(['claude_account_id' => $personal->id]);
    $setup = deepJobSetup();

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $log = TaskLog::where('yak_task_id', $setup['task']->id)->where('message', 'like', 'Deep review waits%')->sole();
    expect($review->deep_review['held'])->toMatchArray(['account' => "Jane's account", 'percent' => null])
        ->and($log->message)->toContain("Claude account Jane's account is near its 5-hour limit")
        ->and(json_encode([$review->deep_review, $log->toArray()]))->not->toContain('Secret side project')->not->toContain('0.86')->not->toContain('86%');
});

it('reads the usage of the account that covers the shared one', function () {
    $shared = deepJobAccountAt(0.99);
    $personal = ClaudeAccount::factory()->for(User::factory(), 'owner')->create();
    $shared->forceFill(['covered_by_account_id' => $personal->id, 'covered_until' => now()->addHour(), 'usage_limit_resets_at' => now()->addHour()])->save();
    $setup = deepJobSetup();

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('done');
});

it('waits without a sandbox when the account runs its full number of deep reviews', function () {
    $account = ClaudeAccount::factory()->system()->create(['is_default' => true, 'max_concurrent_deep_reviews' => 1]);
    TaskRun::factory()->create(['kind' => TaskRunKind::ReviewDeep, 'claude_account_id' => $account->id, 'account_slot_held_at' => now()]);
    $setup = deepJobSetup(['queueDeep' => false]);
    PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'commit_sha_reviewed' => json_decode($setup['task']->context, true)['head_sha'], 'deep_review' => ['status' => 'pending'],
    ]);
    $job = new RunYakReviewJob($setup['task']);
    $job->withFakeQueueInteractions();

    $job->handle($setup['agent']);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($setup['agent']->calls)->toBe([])
        ->and($setup['state']->destroyed ?? false)->toBeFalse();
    $job->assertReleased(30);
});

it('runs the held deep pass once a person resumed it, past the usage cap and only that', function () {
    deepJobAccountAt(0.99, CarbonImmutable::now()->addHours(2));
    $setup = deepJobSetup();
    $job = new RunYakReviewJob($setup['task']);
    $job->withFakeQueueInteractions();
    $job->handle($setup['agent']);
    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    expect($review->deep_review['held'])->not->toBeNull();

    $review->update(['deep_review' => [...$review->deep_review, 'held' => null, 'usage_override' => true]]);
    deepJobRun($setup);

    $review->refresh();
    expect($review->deep_review['status'])->toBe('done')
        ->and($review->deep_review['usage_override'] ?? null)->toBeNull()
        ->and($review->deep_review['held'] ?? null)->toBeNull();
});

it('runs the deep pass when the account is below the limit or its reading is from a window that has reset', function (float $utilisation, string $resetsIn) {
    deepJobAccountAt($utilisation, CarbonImmutable::now()->modify($resetsIn));
    $setup = deepJobSetup();

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    expect($setup['agent']->calls)->toHaveCount(2)
        ->and($review->deep_review['status'])->toBe('done')
        ->and($review->deep_review['held'] ?? null)->toBeNull();
})->with([
    'below the limit' => [0.79, '+2 hours'],
    'window already reset' => [0.99, '-1 minute'],
]);

it('says the account stayed near its limit when the job gives up while the deep run is held', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $review = PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'commit_sha_reviewed' => 'abc123', 'graphics' => ['first' => []],
        'deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 90, 'until' => now()->toIso8601String()]],
    ]);

    (new RunYakReviewJob($setup['task']))->failed(new RuntimeException('retry window over'));

    expect($review->fresh()->deep_review['failure'])->toBe('The Claude account stayed near its 5-hour limit, so the deep review never started.');
});

it('a retried job with a pending plan runs only the deep pass', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $setup['agent'] = (new FakeAgentRunner)->queueResult(deepJobAgentResult('s-deep', summary: deepJobResultJson()));
    $parser = mock(ReviewOutputParser::class);
    $parser->shouldNotReceive('parse');
    app()->instance(ReviewOutputParser::class, $parser);

    $review = PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'pr_url' => $setup['task']->pr_url, 'commit_sha_reviewed' => 'abc123', 'github_review_id' => 7001,
        'deep_review' => [
            'status' => 'pending', 'should_run' => true, 'is_critical' => false,
            'reasons' => [['code' => 'must_fix', 'text' => 'the first review found a problem that blocks the merge']],
            'specialists' => [['name' => 'logic', 'model' => 'fable', 'runs' => 1, 'file_orders' => [['app/Foo.php']]]],
            'optional_specialists' => [],
            'fast' => ['findings' => [], 'summary' => 'Adds retry.', 'decision' => ['event' => 'COMMENT']],
        ],
    ]);

    deepJobRun($setup);

    $review->refresh();

    expect($setup['agent']->calls)->toHaveCount(1)
        ->and($setup['agent']->calls[0]->agents)->toHaveKey('review-logic')
        ->and($setup['state']->reviews)->toHaveCount(1)
        ->and($review->deep_review['status'])->toBe('done')
        ->and($review->github_review_id)->toBe(7001)
        ->and($review->deep_review['fast_github_review_id'])->toBe(7001)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->count())->toBe(1)
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('a retried job with a done plan posts nothing and succeeds', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $setup['agent'] = new FakeAgentRunner;

    PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'pr_url' => $setup['task']->pr_url, 'commit_sha_reviewed' => 'abc123',
        'deep_review' => ['status' => 'done', 'should_run' => true],
    ]);

    deepJobRun($setup);

    expect($setup['agent']->calls)->toBe([])
        ->and($setup['state']->reviews)->toBe([])
        ->and($setup['state']->comments)->toBe([])
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->count())->toBe(1)
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('a retried job with a review that had no deep plan posts nothing and succeeds', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    $setup['agent'] = new FakeAgentRunner;

    PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'pr_url' => $setup['task']->pr_url, 'commit_sha_reviewed' => 'abc123',
    ]);

    deepJobRun($setup);

    expect($setup['agent']->calls)->toBe([])
        ->and($setup['state']->reviews)->toBe([])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

/**
 * @param  array<string, mixed>  $setup
 */
function deepJobEarlierRow(array $setup, string $deepEvent, string $fastEvent): PrReview
{
    $earlierTask = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_url' => $setup['task']->pr_url]);

    return PrReview::factory()->create([
        'yak_task_id' => $earlierTask->id, 'repo' => 'acme/widgets', 'pr_number' => 42, 'pr_url' => $setup['task']->pr_url,
        'commit_sha_reviewed' => 'older', 'github_review_id' => 8002,
        'risk_assessment' => ['event' => $deepEvent],
        'deep_review' => ['status' => 'done', 'fast_github_review_id' => 8001, 'fast' => ['decision' => ['event' => $fastEvent]]],
    ]);
}

it('a later full review dismisses only the reviews of an earlier deep-reviewed row that are not comments', function (string $deepEvent, string $fastEvent, array $dismissed) {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false, 'findings' => []]);
    $earlier = deepJobEarlierRow($setup, $deepEvent, $fastEvent);

    deepJobRun($setup);

    expect($setup['state']->dismissed)->toBe($dismissed)
        ->and($earlier->fresh()->dismissed_at)->not->toBeNull();
})->with([
    'a deep comment over a fast change request' => ['COMMENT', 'REQUEST_CHANGES', [8001]],
    'both comments' => ['COMMENT', 'COMMENT', []],
    'a deep change request over a fast comment' => ['REQUEST_CHANGES', 'COMMENT', [8002]],
    'both change requests' => ['REQUEST_CHANGES', 'REQUEST_CHANGES', [8002, 8001]],
]);

it('keeps trying the other review of a deep-reviewed row when one dismissal fails, and retries the row later', function (int $failing, array $dismissed) {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false, 'findings' => [], 'failDismiss' => [$failing]]);
    $earlier = deepJobEarlierRow($setup, 'REQUEST_CHANGES', 'REQUEST_CHANGES');

    deepJobRun($setup);

    expect($setup['state']->dismissed)->toBe($dismissed)->and($earlier->fresh()->dismissed_at)->toBeNull();
})->with([
    'the deep review fails' => [8002, [8001]],
    'the fast review fails' => [8001, [8002]],
]);

it('never turns a done deep review into a failure when something throws after the post', function () {
    $setup = deepJobSetup();
    $publisher = mock(DeepReviewPublisher::class);
    $publisher->shouldReceive('publish')->andReturnUsing(function (PrReview $review): void {
        $review->update(['deep_review' => [...$review->deep_review, 'status' => 'done']]);

        throw new RuntimeException('dispatch failed after the post');
    });
    app()->instance(DeepReviewPublisher::class, $publisher);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('done')
        ->and(array_filter($setup['state']->comments, fn (string $body): bool => str_contains($body, 'did not finish')))->toBe([])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('keeps the deep run inside the time left in the job', function () {
    $setup = deepJobSetup();

    deepJobRun($setup);

    $job = new RunYakReviewJob(YakTask::factory()->make());

    expect($setup['agent']->calls[1]->timeoutSeconds)->toBeLessThanOrEqual($job->timeout - 180)
        ->and($setup['agent']->calls[1]->timeoutSeconds)->toBeGreaterThanOrEqual(60);
});

it('tells the lead its minutes and steps and hands each specialist the brief', function () {
    config()->set('yak.max_turns', 123);
    $setup = deepJobSetup();

    deepJobRun($setup);

    $request = $setup['agent']->calls[1];
    $minutes = max(5, intdiv($request->timeoutSeconds, 60) - 5);

    expect($request->prompt)->toContain("about {$minutes} minutes and 123 steps of your own")
        ->and($request->agents['review-logic']['prompt'])->toContain('**Title:** Retry')->toContain('Null check missing.');
});

it('names an optional-when rule for every specialist that can be optional', function (string $name) {
    expect(config("yak.pr_review.deep.specialists.{$name}.optional_when"))->toBeString()->not->toBeEmpty();
})->with(['performance', 'data', 'deployment', 'compatibility']);

it("keeps the fast run's teardown timing when no deep pass runs", function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);

    deepJobRun($setup);

    $run = TaskRun::where('yak_task_id', $setup['task']->id)->sole();

    expect($run->kind)->toBe(TaskRunKind::Review)
        ->and($run->teardown_ms)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull();
});

it('reads the result from the reply, wrapped in prose and a fence, and never from a sandbox file', function () {
    $setup = deepJobSetup(['reply' => "Here is the result.\n\n```json\n" . deepJobResultJson() . "\n```\n"]);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('done')
        ->and(array_filter($setup['state']->commands, fn (string $command): bool => str_contains($command, 'cat ')))->toBe([]);
});

it('posts the first review in plain words when the repository asks for it', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain', 'findings' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Null check missing.'],
        ['file' => 'app/Foo.php', 'line' => 13, 'severity' => 'should_fix', 'category' => 'Data', 'body' => 'The loop reads twice.'],
        ['file' => 'app/Foo.php', 'line' => 14, 'severity' => 'consider', 'category' => 'Conventions', 'body' => 'nit: rename this.'],
        ['file' => 'app/Foo.php', 'line' => 99, 'severity' => 'should_fix', 'category' => 'Tests', 'body' => 'No test covers the retry.'],
    ]]);

    deepJobRun($setup);

    [, , , $body, , $comments] = $setup['state']->reviews[0];

    expect(array_column($comments, 'body'))->toBe([
        "**Blocks merge.** Null check missing.\n\n<sub>Correctness</sub>",
        "**Should fix.** The loop reads twice.\n\n<sub>Data</sub>",
        "**Nit.** Rename this.\n\n<sub>Conventions</sub>",
    ])
        ->and($body)->toStartWith('**1 problem blocks this merge.** 2 more should be fixed. There is also 1 nit. The details are inline below, and each proven one shows how it was checked.')
        ->toContain("## Findings outside the diff\n\n")
        ->toContain('- `app/Foo.php:99` **Should fix.** No test covers the retry.')
        ->toContain('<summary>For the reviewer</summary>')
        ->not->toContain('LGTM')
        ->not->toContain('**[');
});

it('says LGTM in plain style when the first review has no findings', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain', 'findings' => []]);

    deepJobRun($setup);

    expect($setup['state']->reviews[0][3])->toStartWith('LGTM');
});

it('keeps the labels first review when the style is labels', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'findings' => []]);

    deepJobRun($setup);

    expect($setup['state']->reviews[0][3])->toStartWith('LGTM');
});

const STATUS_RUNNING_LABELS = '**A deep review is running.** It runs because the first review found a problem that blocks the merge. Yak will add a second review with sandbox-checked findings.';
const STATUS_RUNNING_PLAIN = '**First pass done. A deeper review is still running** because the first review found a problem that blocks the merge. It checks its findings by running code, so it can take ten minutes or more. Watch the *Yak review* check.';

it('writes the status line in the first review in each style', function (string $style, string $line) {
    $setup = deepJobSetup(['style' => $style, 'enforce' => true]);

    deepJobRun($setup);

    expect($setup['state']->reviews[0][3])->toStartWith($line . "\n\n");
})->with([
    'labels' => ['labels', STATUS_RUNNING_LABELS],
    'plain' => ['plain', STATUS_RUNNING_PLAIN],
]);

it('keeps the rest of the first review body so the status line can be edited alone', function () {
    $setup = deepJobSetup(['enforce' => true]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($setup['state']->reviews[0][3])->toBe(STATUS_RUNNING_LABELS . "\n\n" . $review->deep_review['fast']['body']);
});

it('edits the status line of the first review once the deep review posts', function (string $style, string $line) {
    $setup = deepJobSetup(['style' => $style, 'enforce' => true]);

    deepJobRun($setup);

    $running = $style === 'plain' ? STATUS_RUNNING_PLAIN : STATUS_RUNNING_LABELS;
    $rest = substr($setup['state']->reviews[0][3], strlen($running) + 2);

    expect($setup['state']->statusEdits)->toHaveCount(1)
        ->and($setup['state']->statusEdits[0])->toBe([12345, 'acme/widgets', 42, 7001, $line . "\n\n" . $rest]);
})->with([
    'labels' => ['labels', '**The deep review is finished.** See the next review.'],
    'plain' => ['plain', '**First pass.** The deeper review is finished. See the review below.'],
]);

it('edits the status line of the first review when the deep review fails, and keeps the failure comment', function (string $style, string $line) {
    $setup = deepJobSetup(['style' => $style, 'enforce' => true, 'deepAgent' => deepJobAgentResult('s-deep', isError: true)]);

    deepJobRun($setup);

    expect($setup['state']->statusEdits)->toHaveCount(1)
        ->and($setup['state']->statusEdits[0][3])->toBe(7001)
        ->and($setup['state']->statusEdits[0][4])->toStartWith($line . "\n\n")
        ->and($setup['state']->comments)->toHaveCount(1)
        ->and($setup['state']->comments[0])->toContain('The deep review did not finish.');
})->with([
    'labels' => ['labels', '**The deep review did not finish.** This review stands alone.'],
    'plain' => ['plain', '**First pass.** The deeper review did not finish, so this review stands alone.'],
]);

it('changes nothing else when the status line edit fails', function () {
    $setup = deepJobSetup(['enforce' => true, 'statusEditWorks' => false]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($setup['state']->statusEdits)->toHaveCount(1)
        ->and($review->deep_review['status'])->toBe('done')
        ->and($review->github_review_id)->toBe(7002)
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success)
        ->and($setup['state']->comments)->toBe([]);
});

it('does not edit a status line when the repository has no deep review', function () {
    $setup = deepJobSetup(['deepEnabled' => false]);

    deepJobRun($setup);

    expect($setup['state']->statusEdits)->toBe([])->and($setup['state']->reviews[0][3])->not->toContain('deep review');
});

it('shows the review as a check on the commit from the start to the deep review', function () {
    $setup = deepJobSetup(['enforce' => true]);

    deepJobRun($setup);

    $state = $setup['state'];

    expect($state->checkCreates)->toHaveCount(1)
        ->and($state->checkCreates[0][0])->toBe(12345)->and($state->checkCreates[0][1])->toBe('acme/widgets')
        ->and($state->checkCreates[0][2])->toBe([
            'name' => 'Yak review', 'head_sha' => 'abc123', 'status' => 'in_progress',
            'details_url' => TaskPageUrl::for($setup['task']),
            'output' => ['title' => 'Reviewing', 'summary' => 'The first review is running.'],
        ])
        ->and(json_decode((string) $setup['task']->fresh()->context, true)['review_check_run_id'])->toBe(8800)
        ->and($state->checkUpdates)->toHaveCount(2)
        ->and($state->checkUpdates[0][2])->toBe(8800)
        ->and($state->checkUpdates[0][3])->toMatchArray(['status' => 'in_progress', 'output' => ['title' => 'First review posted. Deep review running.', 'summary' => 'The first review is posted. The deeper review checks its findings by running code.']])
        ->and($state->checkUpdates[1][2])->toBe(8800)
        ->and($state->checkUpdates[1][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])
        ->and($state->checkUpdates[1][3]['output']['title'])->toBe('Done · 2 block merge')
        ->and($state->checkUpdates[1][3])->toHaveKey('completed_at');
});

it('completes the check right after the first review when no deep review runs', function () {
    $setup = deepJobSetup(['findings' => [], 'queueDeep' => false]);

    deepJobRun($setup);

    expect($setup['state']->checkUpdates)->toHaveCount(1)
        ->and($setup['state']->checkUpdates[0][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'success'])
        ->and($setup['state']->checkUpdates[0][3]['output']['title'])->toBe('Done · no problems found');
});

it('counts the questions of the deep review in the completed title', function () {
    $reply = json_encode(['version' => 1, 'summary' => 'x', 'specialists' => [], 'candidates' => [[
        'source' => 'specialist', 'fast_finding' => null, 'raised_by' => ['logic#1'], 'file' => 'app/Foo.php', 'line' => 12,
        'severity' => 'should_fix', 'category' => 'Correctness', 'claim' => 'A retry may run twice.', 'failure_scenario' => 'x',
        'outcome' => 'unproven', 'evidence' => '', 'proof_command' => null, 'proof_output' => null, 'suggestion' => null, 'question' => 'Do two workers pick the job up?',
    ]]]);
    $setup = deepJobSetup(['style' => 'plain', 'findings' => [['file' => 'app/Foo.php', 'line' => 13, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Null check missing.']], 'reply' => $reply, 'enforce' => true]);

    deepJobRun($setup);

    expect(end($setup['state']->checkUpdates)[3]['output']['title'])->toBe('Done · 1 blocks merge, 1 question')
        ->and(end($setup['state']->checkUpdates)[3]['conclusion'])->toBe('neutral');
});

it('completes the check as neutral when the deep review does not finish', function () {
    $setup = deepJobSetup(['enforce' => true, 'deepAgent' => deepJobAgentResult('s-deep', isError: true)]);

    deepJobRun($setup);

    $last = end($setup['state']->checkUpdates);

    expect($setup['state']->checkUpdates)->toHaveCount(2)
        ->and($last[3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])
        ->and($last[3]['output']['title'])->toBe('First review posted. The deep review did not finish.');
});

it('completes the check as neutral when the review job fails', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $setup['agent'] = (new FakeAgentRunner)->queueResult(deepJobAgentResult('s-fast', isError: true));

    deepJobRun($setup);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($setup['state']->checkUpdates)->toHaveCount(1)
        ->and($setup['state']->checkUpdates[0][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])
        ->and($setup['state']->checkUpdates[0][3]['output']['title'])->toBe('The review did not finish.');
});

it('skips the check when the app cannot create one', function () {
    $setup = deepJobSetup(['checkRunId' => null]);

    deepJobRun($setup);

    expect($setup['state']->checkCreates)->toHaveCount(1)
        ->and($setup['state']->checkUpdates)->toBe([])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('reuses the check of an earlier attempt and completes it after the deep review of a retry', function () {
    $setup = deepJobSetup(['queueDeep' => false, 'metadata' => ['review_check_run_id' => 8800]]);
    $setup['agent'] = (new FakeAgentRunner)->queueResult(deepJobAgentResult('s-deep', summary: deepJobResultJson()));
    PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'pr_url' => $setup['task']->pr_url, 'commit_sha_reviewed' => 'abc123', 'github_review_id' => 7001,
        'deep_review' => [
            'status' => 'pending', 'should_run' => true, 'is_critical' => false,
            'reasons' => [['code' => 'must_fix', 'text' => 'the first review found a problem that blocks the merge']],
            'specialists' => [['name' => 'logic', 'model' => 'fable', 'runs' => 1, 'file_orders' => [['app/Foo.php']]]],
            'optional_specialists' => [],
            'fast' => ['findings' => [], 'summary' => 'Adds retry.', 'decision' => ['event' => 'COMMENT']],
        ],
    ]);

    deepJobRun($setup);

    expect($setup['state']->checkCreates)->toBe([])
        ->and($setup['state']->checkUpdates)->toHaveCount(1)
        ->and($setup['state']->checkUpdates[0][2])->toBe(8800)
        ->and($setup['state']->checkUpdates[0][3]['status'])->toBe('completed');
});

it('completes the check of a retried job whose deep review was already done', function () {
    $setup = deepJobSetup(['queueDeep' => false, 'metadata' => ['review_check_run_id' => 8800]]);
    $setup['agent'] = new FakeAgentRunner;
    PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'pr_url' => $setup['task']->pr_url, 'commit_sha_reviewed' => 'abc123',
        'deep_review' => ['status' => 'done', 'should_run' => true, 'tally' => ['blocking' => 1, 'should_fix' => 0, 'questions' => 0]],
    ]);

    deepJobRun($setup);

    expect($setup['state']->checkUpdates)->toHaveCount(1)
        ->and($setup['state']->checkUpdates[0][3]['output']['title'])->toBe('Done · 1 blocks merge');
});

it('never creates or updates a check for a repository with the deep review off', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);

    deepJobRun($setup);

    expect($setup['state']->checkCreates)->toBe([])
        ->and($setup['state']->checkUpdates)->toBe([])
        ->and(json_decode((string) $setup['task']->fresh()->context, true))->not->toHaveKey('review_check_run_id');
});

it('never creates a check for a repository with the deep review off, even when the review fails', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    $setup['agent'] = (new FakeAgentRunner)->queueResult(deepJobAgentResult('s-fast', isError: true));

    deepJobRun($setup);

    expect($setup['state']->checkCreates)->toBe([])->and($setup['state']->checkUpdates)->toBe([]);
});

it('does not fail the review when the check cannot be created', function () {
    $setup = deepJobSetup(['checkRunId' => 'throw']);

    deepJobRun($setup);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Success)
        ->and($setup['state']->reviews)->toHaveCount(2)
        ->and($setup['state']->checkUpdates)->toBe([]);
});

it('does not fail the review when the check cannot be updated', function () {
    $setup = deepJobSetup(['checkUpdateWorks' => false]);

    deepJobRun($setup);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Success)
        ->and($setup['state']->reviews)->toHaveCount(2)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('done');
});

it('leaves the watch-the-check sentence out of the plain status line when no check exists', function () {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true, 'checkRunId' => null]);

    deepJobRun($setup);

    $line = strstr($setup['state']->reviews[0][3], "\n\n", true);

    expect($line)->toBe(str_replace(' Watch the *Yak review* check.', '', STATUS_RUNNING_PLAIN));
});

it('completes a running check when the job fails for good', function () {
    $setup = deepJobSetup(['queueDeep' => false, 'metadata' => ['review_check_run_id' => 8800]]);

    (new RunYakReviewJob($setup['task']->fresh()))->failed(new RuntimeException('The job timed out.'));

    expect($setup['state']->checkUpdates)->toHaveCount(1)
        ->and($setup['state']->checkUpdates[0][2])->toBe(8800)
        ->and($setup['state']->checkUpdates[0][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])
        ->and($setup['state']->checkUpdates[0][3]['output']['title'])->toBe('The review did not finish.')
        ->and(json_decode((string) $setup['task']->fresh()->context, true)['review_check_completed'])->toBeTrue();
});

it('does nothing when the job fails for good and the check is already completed', function () {
    $setup = deepJobSetup(['queueDeep' => false, 'metadata' => ['review_check_run_id' => 8800, 'review_check_completed' => true]]);

    (new RunYakReviewJob($setup['task']->fresh()))->failed(new RuntimeException('The job timed out.'));

    expect($setup['state']->checkUpdates)->toBe([]);
});

it('does nothing when the job fails for good for a repository with the deep review off', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);

    (new RunYakReviewJob($setup['task']->fresh()))->failed(new RuntimeException('The job timed out.'));

    expect($setup['state']->checkUpdates)->toBe([]);
});

it('does not complete the check twice when the job handled its own failure', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $setup['agent'] = (new FakeAgentRunner)->queueResult(deepJobAgentResult('s-fast', isError: true));

    deepJobRun($setup);
    (new RunYakReviewJob($setup['task']->fresh()))->failed(new RuntimeException('again'));

    expect($setup['state']->checkUpdates)->toHaveCount(1);
});

it('still completes the check when something throws after the deep review posted', function () {
    $setup = deepJobSetup(['enforce' => true]);
    $calls = 0;
    $status = mock(FirstReviewStatus::class);
    $status->shouldReceive('finish')->andReturnUsing(function () use (&$calls): void {
        if (++$calls === 1) {
            throw new RuntimeException('something after the post');
        }
    });
    app()->instance(FirstReviewStatus::class, $status);

    deepJobRun($setup);

    $last = end($setup['state']->checkUpdates);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('done')
        ->and($last[3]['status'])->toBe('completed')
        ->and($last[3]['output']['title'])->toBe('Done · 2 block merge')
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('never lets a failing settings read stop the review or create a check', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $repository = Mockery::mock(Repository::class)->makePartial();
    $repository->shouldReceive('settings')->andThrow(new RuntimeException('config unreadable'));
    $metadata = ['head_sha' => 'abc123'];

    app(ReviewCheck::class)->start($setup['task'], $repository, $metadata);

    expect($metadata)->toBe(['head_sha' => 'abc123'])->and($setup['state']->checkCreates)->toBe([]);
});

it('stores the decision and the first review numbers when no trigger fires', function () {
    $setup = deepJobSetup(['findings' => [], 'queueDeep' => false]);

    deepJobRun($setup);

    $pipeline = PrReview::where('yak_task_id', $setup['task']->id)->sole()->pipeline;

    expect($pipeline['decision']['ran'])->toBeFalse()
        ->and($pipeline['decision']['skip'])->toBe('no_trigger')
        ->and($pipeline['decision']['reasons'])->toBe([])
        ->and($pipeline['decision']['large_change_lines'])->toBe((int) config('yak.pr_review.deep.large_change_lines'))
        ->and($pipeline['first']['steps'])->toBe(4)
        ->and($pipeline['first']['cost_usd'])->toBe(0.25)
        ->and($pipeline['first']['started_at'])->toBeString()
        ->and($pipeline['first']['finished_at'])->toBeString()
        ->and($pipeline['posted_first_at'])->toBeString()
        ->and($pipeline['first_tally'])->toBe(['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0]);
});

it('stores the plan reasons when a deep review is planned', function () {
    $setup = deepJobSetup();

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($review->pipeline['decision']['ran'])->toBeTrue()
        ->and($review->pipeline['decision']['skip'])->toBe('')
        ->and($review->pipeline['decision']['reasons'])->toBe(array_column($review->deep_review['reasons'], 'text'));
});

it('stores that the repository has the deep review off', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->pipeline['decision']['skip'])->toBe('repository_off');
});

it('stores planner_failed when the planner throws', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $planner = mock(DeepReviewPlanner::class);
    $planner->shouldReceive('plan')->andThrow(new RuntimeException('classifier down'));
    app()->instance(DeepReviewPlanner::class, $planner);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();

    expect($review->pipeline['decision']['ran'])->toBeFalse()
        ->and($review->pipeline['decision']['skip'])->toBe('planner_failed')
        ->and($review->deep_review)->toBeNull();
});

/**
 * Four findings on one file: three on diff lines and one outside the diff.
 *
 * @return list<array<string, mixed>>
 */
function graphicsJobFindings(): array
{
    return [
        ['file' => 'app/Foo.php', 'line' => 12, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Null check missing.'],
        ['file' => 'app/Foo.php', 'line' => 13, 'severity' => 'should_fix', 'category' => 'Data', 'body' => 'The loop reads twice.'],
        ['file' => 'app/Foo.php', 'line' => 14, 'severity' => 'consider', 'category' => 'Conventions', 'body' => 'nit: rename this.'],
        ['file' => 'app/Foo.php', 'line' => 99, 'severity' => 'should_fix', 'category' => 'Tests', 'body' => 'No test covers the retry.'],
    ];
}

it('stores no graphics and posts no table in labels style', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'findings' => graphicsJobFindings()]);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->graphics)->toBeNull()
        ->and($setup['state']->reviews[0][3])->not->toContain('| File | Findings |');
});

it('stores the parts of a final plain first review and posts them with the text table', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain', 'findings' => graphicsJobFindings()]);

    deepJobRun($setup);

    $first = PrReview::where('yak_task_id', $setup['task']->id)->sole()->graphics['first'];
    $parts = ReviewBodyParts::fromArray($first['parts']);
    $link = fn (int $line): string => '[L' . $line . '](https://github.com/acme/widgets/pull/42/files#diff-' . hash('sha256', 'app/Foo.php') . 'R' . $line . ')';

    expect($setup['state']->reviews[0][3])->toBe($parts->text())
        ->and($parts->before)->toBe('')
        ->and($parts->verdict)->toBe('**1 problem blocks this merge.** 2 more should be fixed. There is also 1 nit. The details are inline below, and each proven one shows how it was checked.')
        ->and($parts->table)->toBe("| File | Findings |\n| --- | --- |\n| `app/Foo.php` | {$link(12)} blocks merge, {$link(13)} should fix, {$link(99)} should fix, {$link(14)} nit |")
        ->and($parts->after)->toStartWith("## Findings outside the diff\n\n")
        ->and($first)->toMatchArray([
            'github_review_id' => 7001, 'is_final' => true, 'status_line' => '',
            'counts' => ['blocking' => 1, 'should_fix' => 2, 'questions' => 0, 'nits' => 1],
            'has_inline_comments' => true, 'commit' => 'abc123', 'yak_opened' => false, 'applied' => null,
            'details' => ['proof' => null, 'earlier' => null, 'checked_by' => null],
        ])
        // The double returns one inline comment, the first line comment's.
        ->and($first['items'])->toBe([
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
            ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
            ['file' => 'app/Foo.php', 'line' => 14, 'kind' => 'nit', 'comment_id' => null],
            ['file' => 'app/Foo.php', 'line' => 99, 'kind' => 'should_fix', 'comment_id' => null],
        ]);
});

it('posts no table on a plain first review that a deeper review follows, and keeps the body without the status line', function () {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true, 'findings' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Null check missing.'],
        ['file' => 'app/Foo.php', 'line' => 13, 'severity' => 'should_fix', 'category' => 'Data', 'body' => 'The loop reads twice.'],
    ]]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $first = $review->graphics['first'];
    $parts = ReviewBodyParts::fromArray($first['parts']);

    expect($setup['state']->reviews[0][3])->toBe(STATUS_RUNNING_PLAIN . "\n\n" . $parts->text())
        ->not->toContain('| File | Findings |')
        ->and($review->deep_review['fast']['body'])->toBe($parts->text())
        ->and($parts->table)->toBe('')
        ->and($first['is_final'])->toBeFalse()
        ->and($first['status_line'])->toBe(STATUS_RUNNING_PLAIN)
        ->and($first['github_review_id'])->toBe(7001)
        ->and($first['items'])->toBe([
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
            ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
        ]);
});

it('posts the deep review with the text table over the combined items and stores its state', function () {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true]);

    deepJobRun($setup);

    $graphics = deepJobStoreDeepGraphics(PrReview::where('yak_task_id', $setup['task']->id)->sole())->graphics;
    $deep = $graphics['deep'];
    $parts = ReviewBodyParts::fromArray($deep['parts']);

    expect($setup['state']->reviews[1][3])->toBe($parts->text())
        ->and($parts->table)->toStartWith("| File | Findings |\n| --- | --- |\n| `app/Foo.php` | [L12]")
        ->and($deep)->toMatchArray([
            'github_review_id' => 7002, 'is_final' => true, 'status_line' => '',
            'counts' => ['blocking' => 2, 'should_fix' => 0, 'questions' => 0, 'nits' => 0],
            'has_inline_comments' => true, 'commit' => 'abc123', 'yak_opened' => false, 'applied' => null,
            'details' => ['proof' => '1 reproduced by running code', 'earlier' => null, 'checked_by' => 'logic'],
        ])
        ->and($deep['items'])->toBe([
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7102],
        ])
        ->and($graphics['first']['is_final'])->toBeFalse();
});

it('stores the parts without comment ids when GitHub rejects the line comments', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain', 'findings' => graphicsJobFindings(), 'rejectLineComments' => true]);

    deepJobRun($setup);

    $first = PrReview::where('yak_task_id', $setup['task']->id)->sole()->graphics['first'];
    $parts = ReviewBodyParts::fromArray($first['parts']);

    expect($setup['state']->reviews)->toHaveCount(2)
        ->and($setup['state']->reviews[1][3])->toBe($parts->text())
        ->and($parts->verdict)->toBe('**1 problem blocks this merge.** 2 more should be fixed. There is also 1 nit.')
        ->and($parts->table)->toContain('| `app/Foo.php` |')
        ->and($parts->after)->toContain('GitHub rejected the original review; posted as a comment only.')
        ->and($first['github_review_id'])->toBe(7002)
        ->and($first['has_inline_comments'])->toBeFalse()
        ->and(array_column($first['items'], 'comment_id'))->toBe([null, null, null, null]);
});

it('builds both forms of a plain first review that GitHub made a comment-only review', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain', 'findings' => graphicsJobFindings(), 'rejectLineComments' => true]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $graphics = $review->graphics;
    $graphics['first']['applied'] = ['card' => null, 'pills' => true, 'maps' => [], 'at' => 'now'];
    $withPills = (clone $review)->forceFill(['graphics' => $graphics]);
    $pillsBody = ReviewBodyComposer::compose($withPills, 'first');

    expect(ReviewBodyComposer::compose($review, 'first'))->toBe($setup['state']->reviews[1][3])
        ->and($pillsBody)->toContain('<a href="https://github.com/acme/widgets/blob/abc123/app/Foo.php#L12"><img')
        ->and($pillsBody)->toContain('<a href="https://github.com/acme/widgets/blob/abc123/app/Foo.php#L99"><img')
        ->and($pillsBody)->not->toContain('discussion_r')
        ->and($pillsBody)->toEndWith('GitHub rejected the original review; posted as a comment only.');
});

it('stores whether Yak opened the pull request', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain']);
    YakTask::factory()->create(['repo' => 'acme/widgets', 'pr_number' => 42, 'mode' => TaskMode::Fix]);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->graphics['first']['yak_opened'])->toBeTrue();
});

it('treats the pull request as opened by Yak when the lookup fails', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain']);
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'thread_repositories')) {
            throw new RuntimeException('The database went away');
        }
    });

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->graphics['first']['yak_opened'])->toBeTrue()
        ->and($setup['state']->reviews)->toHaveCount(1);
});

it('posts a plain re-review as its stored status line and parts, with the rollup line, the policy note and the second-round hint', function (bool $deepEnabled) {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true, 'deepEnabled' => $deepEnabled, 'queueDeep' => false, 'findings' => graphicsJobFindings()]);
    $setup['agent']->queueException(new RuntimeException('stop here'));
    $earlier = PrReview::factory()->create(['repo' => 'acme/widgets', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/widgets/pull/42', 'dismissed_at' => now()]);
    PrReviewComment::factory()->create(['pr_review_id' => $earlier->id, 'github_comment_id' => 777, 'file_path' => 'app/Foo.php', 'line_number' => 3, 'severity' => 'should_fix']);
    $parser = mock(ReviewOutputParser::class);
    $parser->shouldReceive('parse')->andReturn(new ParsedReview('Adds retry.', 'Approve with suggestions', 'ok',
        array_map(fn (array $finding): ReviewFinding => ReviewFinding::fromArray($finding), graphicsJobFindings()),
        priorFindings: [new ParsedPriorFinding(777, ParsedPriorFinding::STATUS_FIXED, 'Fixed.')]));
    app()->instance(ReviewOutputParser::class, $parser);
    app(GitHubAppService::class)->shouldReceive('listReviewThreads')->andReturn([]);
    app(GitHubAppService::class)->shouldReceive('resolveReviewThreadsOf')->once()->with(Mockery::any(), 'acme/widgets', 42, [777]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $first = $review->graphics['first'];
    $parts = ReviewBodyParts::fromArray($first['parts']);
    $posted = $setup['state']->reviews[0][3];
    // The deeper review stopped after the post; the review as posted still had it running.
    $asPosted = $deepEnabled
        ? (clone $review)->forceFill(['deep_review' => [...$review->deep_review, 'status' => 'running', 'fast' => array_diff_key($review->deep_review['fast'], ['status_line' => true])]])
        : $review;

    expect($posted)->toBe(($first['status_line'] === '' ? '' : $first['status_line'] . "\n\n") . $parts->text())
        ->and($first['status_line'] === '')->toBe(! $deepEnabled)
        ->and($parts->before)->toStartWith('**Status of prior findings:**')
        ->and($parts->after)->toContain('<summary>Yak review policy</summary>')
        ->and($parts->after)->toEndWith('When you have addressed these, resolve the threads or comment /yak review, and Yak will look again.')
        ->and(ReviewBodyComposer::compose($asPosted, 'first'))->toBe($posted);
})->with([
    'with a deeper review planned' => [true],
    'as the final review' => [false],
]);

it('queues the graphics of each plain review and never of a labels review', function (string $style) {
    $setup = deepJobSetup(['style' => $style, 'enforce' => true]);

    deepJobRun($setup);

    $isPlain = $style === 'plain';
    Queue::assertPushedTimes(AddReviewGraphicsJob::class, $isPlain ? 2 : 0);
    if ($isPlain) {
        $reviewId = PrReview::where('yak_task_id', $setup['task']->id)->sole()->id;
        Queue::assertPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->prReviewId === $reviewId && $job->which === 'first');
        Queue::assertPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->which === 'deep');
    }
})->with(['plain', 'labels']);

it('queues no graphics for a deeper review that failed', function () {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true, 'deepAgent' => deepJobAgentResult('s-deep', isError: true)]);

    deepJobRun($setup);

    // The job of the first review has not started here, so the one the failure queues is the same unique job.
    Queue::assertPushedTimes(AddReviewGraphicsJob::class, 1);
    Queue::assertNotPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->which === 'deep');
});

it('builds the text form of a final plain first review exactly as it was posted', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'style' => 'plain', 'findings' => graphicsJobFindings()]);

    deepJobRun($setup);

    expect(ReviewBodyComposer::compose(PrReview::where('yak_task_id', $setup['task']->id)->sole(), 'first'))->toBe($setup['state']->reviews[0][3]);
});

it('builds the text forms of a plain first and deep review exactly as they were posted and edited', function () {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true]);

    deepJobRun($setup);

    $review = deepJobStoreDeepGraphics(PrReview::where('yak_task_id', $setup['task']->id)->sole());
    $running = (clone $review)->forceFill(['deep_review' => [...$review->deep_review, 'status' => 'running', 'fast' => array_diff_key($review->deep_review['fast'], ['status_line' => true])]]);

    expect(ReviewBodyComposer::compose($review, 'deep'))->toBe($setup['state']->reviews[1][3])
        ->and(ReviewBodyComposer::compose($running, 'first'))->toBe($setup['state']->reviews[0][3])
        ->and(ReviewBodyComposer::compose($review, 'first'))->toBe($setup['state']->statusEdits[0][4])
        ->and($setup['state']->statusEdits[0][4])->toBe('**First pass.** The deeper review is finished. See the review below.' . substr($setup['state']->reviews[0][3], strlen(STATUS_RUNNING_PLAIN)));
});

it('adds the text table to a plain first review whose deeper review failed', function () {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true, 'findings' => graphicsJobFindings(), 'deepAgent' => deepJobAgentResult('s-deep', isError: true)]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $first = $review->graphics['first'];
    $parts = ReviewBodyParts::fromArray($first['parts']);
    $table = FindingsTable::text(array_map(ReviewItem::fromArray(...), $first['items']), 'https://github.com/acme/widgets/pull/42');

    expect($setup['state']->reviews[0][3])->toBe(STATUS_RUNNING_PLAIN . "\n\n" . $parts->text())
        ->and($table)->toStartWith('| File | Findings |')
        ->and($setup['state']->statusEdits[0][4])->toBe('**First pass.** The deeper review did not finish, so this review stands alone.' . "\n\n" . $parts->with($parts->verdict, $table))
        ->and(ReviewBodyComposer::compose($review, 'first'))->toBe($setup['state']->statusEdits[0][4]);
});

it('marks a plain deep review that died with the job failed, so the first review becomes final', function () {
    $setup = deepJobSetup(['style' => 'plain', 'enforce' => true, 'queueDeep' => false]);
    $setup['agent']->queueException(new AccountSlotUnavailable('no slot'));
    try {
        deepJobRun($setup);
    } catch (AccountSlotUnavailable) {
    }
    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $review->update(['deep_review' => [...$review->deep_review, 'status' => 'running']]);

    (new RunYakReviewJob($setup['task']->fresh()))->failed(new RuntimeException('The job timed out.'));

    $review->refresh();

    expect($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['fast']['status_line'])->toBe('failed')
        ->and(end($setup['state']->statusEdits)[4])->toStartWith('**First pass.** The deeper review did not finish, so this review stands alone.')
        ->and(ReviewBodyComposer::isFinal($review, 'first'))->toBeTrue();
    Queue::assertPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->which === 'first');
});

it('leaves a labels deep review that died with the job as it is', function () {
    $setup = deepJobSetup(['enforce' => true, 'queueDeep' => false]);
    $setup['agent']->queueException(new AccountSlotUnavailable('no slot'));
    try {
        deepJobRun($setup);
    } catch (AccountSlotUnavailable) {
    }
    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $review->update(['deep_review' => [...$review->deep_review, 'status' => 'running']]);

    (new RunYakReviewJob($setup['task']->fresh()))->failed(new RuntimeException('The job timed out.'));

    expect($review->fresh()->deep_review['status'])->toBe('running')
        ->and($setup['state']->statusEdits)->toBe([]);
});

it('lets a deep review wait longer than a burst of reviews on one account takes', function () {
    $this->freezeTime();

    expect((new RunYakReviewJob(YakTask::factory()->create()))->retryUntil()->getTimestamp())->toBe(now()->addDay()->getTimestamp());
});

it('stores every finding of the first review whatever its placement, with the capped one never posted', function () {
    config()->set('yak.pr_review.max_findings_per_review', 3);
    $setup = deepJobSetup(['deepEnabled' => false, 'findings' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Inside the diff.'],
        ['file' => 'app/Foo.php', 'line' => 999, 'severity' => 'should_fix', 'category' => 'Tests', 'body' => 'Outside the diff.'],
        ['file' => 'app/Foo.php', 'line' => 998, 'severity' => 'consider', 'category' => 'Clean Code', 'body' => 'A nit outside the diff.'],
        ['file' => 'app/Foo.php', 'line' => 12, 'severity' => 'should_fix', 'category' => 'Performance', 'body' => 'Cut by the cap.'],
    ]]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $findings = $review->findings()->orderBy('id')->get();
    $inline = $findings->firstWhere('placement', 'inline');

    expect($findings->pluck('placement')->all())->toBe(['inline', 'body', 'nitpick', 'capped'])
        ->and($findings->pluck('finding_number')->all())->toBe([1, 2, 3, null])
        ->and($findings->pluck('source')->unique()->all())->toBe(['fast'])
        ->and($findings->pluck('round')->unique()->all())->toBe([1])
        ->and($findings->pluck('review_scope')->unique()->all())->toBe(['full'])
        ->and($findings->pluck('pr_url')->unique()->all())->toBe(['https://github.com/acme/widgets/pull/42'])
        ->and($inline->pr_review_comment_id)->toBe(PrReviewComment::sole()->id)
        ->and($inline->severity)->toBe('must_fix')
        ->and($inline->category)->toBe('Correctness')
        ->and($inline->body)->toBe('Inside the diff.')
        ->and($findings->whereNotNull('pr_review_comment_id'))->toHaveCount(1)
        ->and($findings->firstWhere('placement', 'capped')->body)->toBe('Cut by the cap.')
        ->and(PrReviewComment::count())->toBe(1)
        ->and($review->risk_assessment['risk'])->toBe('unknown');
});

it('numbers the round of a later review of the same pull request', function () {
    $setup = deepJobSetup(['deepEnabled' => false]);
    PrReview::factory()->create(['yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review])->id, 'pr_url' => 'https://github.com/acme/widgets/pull/42', 'repo' => 'acme/widgets', 'pr_number' => 42, 'dismissed_at' => now()]);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->findings()->sole()->round)->toBe(2);
});

it('keeps the review when its findings cannot be stored', function () {
    $setup = deepJobSetup(['deepEnabled' => false]);
    $recorder = mock(ReviewFindingRecorder::class);
    $recorder->shouldReceive('recordFast')->andThrow(new RuntimeException('disk full'));
    app()->instance(ReviewFindingRecorder::class, $recorder);

    deepJobRun($setup);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->exists())->toBeTrue();
});

it('records the kind and reset time of a review stopped by the usage limit', function () {
    $resetsAt = CarbonImmutable::parse('2026-12-17 14:00:00', 'UTC');
    $setup = deepJobSetup(['queueDeep' => false]);
    $setup['agent'] = (new FakeAgentRunner)->queueResult(AgentRunResult::classifiedFailure(
        TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', $resetsAt),
        'usage_limit',
    ));

    deepJobRun($setup);

    $task = $setup['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->failure_kind)->toBe(ReviewFailureKind::UsageLimit)
        ->and($task->resets_at?->toIso8601String())->toBe($resetsAt->toIso8601String())
        ->and($task->stop_summary)->toContain('resets at 14:00 UTC');
});

it('records the kind of the other ways a review fails', function (Closure $arrange, ReviewFailureKind $kind) {
    $setup = deepJobSetup(['queueDeep' => false]);
    $arrange($setup);

    deepJobRun($setup);

    $task = $setup['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->failure_kind)->toBe($kind)
        ->and($task->resets_at)->toBeNull();
})->with([
    'timeout' => [function (array &$setup): void {
        $setup['agent'] = (new FakeAgentRunner)->queueResult(AgentRunResult::failure('The agent run timed out after 600 seconds', '{}'));
    }, ReviewFailureKind::Timeout],
    'output' => [function (array &$setup): void {
        $parser = mock(ReviewOutputParser::class);
        $parser->shouldReceive('parse')->andThrow(new RuntimeException('`findings` must be an array.'));
        app()->instance(ReviewOutputParser::class, $parser);
    }, ReviewFailureKind::Output],
    'sandbox' => [function (array &$setup): void {
        $sandbox = mock(IncusSandboxManager::class)->shouldIgnoreMissing();
        $sandbox->shouldReceive('create')->andThrow(new RuntimeException('The sandbox could not be created'));
        app()->instance(IncusSandboxManager::class, $sandbox);
    }, ReviewFailureKind::Sandbox],
    'other' => [function (array &$setup): void {
        $setup['agent'] = (new FakeAgentRunner)->queueResult(AgentRunResult::failure('boom', ''));
    }, ReviewFailureKind::Other],
]);

it('records the kind of a failed deep review beside its reason', function (AgentRunResult|string $deep, string $kind, ?string $resetsAt) {
    $setup = deepJobSetup($deep instanceof AgentRunResult ? ['deepAgent' => $deep] : ['reply' => $deep]);

    deepJobRun($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    expect($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['failure_kind'])->toBe($kind)
        ->and($review->deep_review['resets_at'])->toBe($resetsAt);
})->with([
    'usage limit' => [fn () => AgentRunResult::classifiedFailure(TaskStop::claudeAccountUnavailable(false, 'limit', CarbonImmutable::parse('2026-12-17 14:00:00', 'UTC')), 'usage_limit'), 'usage_limit', '2026-12-17T14:00:00+00:00'],
    'timeout' => [fn () => AgentRunResult::failure('The agent run timed out after 600 seconds', '{}'), 'timeout', null],
    'invalid result' => ['I could not finish.', 'output', null],
    'other' => [fn () => AgentRunResult::failure('boom', ''), 'other', null],
]);

it('records a deep review that never started because the account stayed near its limit as a usage limit', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    $until = now()->addMinutes(20)->toIso8601String();
    $review = PrReview::factory()->create([
        'yak_task_id' => $setup['task']->id, 'repo' => 'acme/widgets', 'pr_number' => 42,
        'commit_sha_reviewed' => 'abc123', 'graphics' => ['first' => []],
        'deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 90, 'until' => $until]],
    ]);

    (new RunYakReviewJob($setup['task']))->failed(new RuntimeException('retry window over'));

    expect($review->fresh()->deep_review)->toMatchArray(['status' => 'failed', 'failure_kind' => 'usage_limit', 'resets_at' => $until]);
});

it('holds the deep run at the account cap an admin saved, not the config one', function () {
    $this->freezeTime();
    app(DeepReviewSettings::class)->storeGlobal(['max_account_usage' => 0.5]);
    deepJobAccountAt(0.6, CarbonImmutable::now()->addHours(2));
    $setup = deepJobSetup();
    $job = new RunYakReviewJob($setup['task']);
    $job->withFakeQueueInteractions();

    $job->handle($setup['agent']);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['held']['percent'])->toBe(60);
});

it('runs the deep pass at an account level the config would hold when the saved cap is higher', function () {
    app(DeepReviewSettings::class)->storeGlobal(['max_account_usage' => 0.95]);
    deepJobAccountAt(0.86);
    $setup = deepJobSetup();

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('done');
});

it('records the large change threshold the repository runs with', function () {
    $setup = deepJobSetup(['findings' => [], 'queueDeep' => false]);
    app(DeepReviewSettings::class)->storeGlobal(['large_change_lines' => 700]);
    Repository::where('slug', 'acme/widgets')->sole()->update(['pr_review_deep_overrides' => ['large_change_lines' => 1500]]);

    deepJobRun($setup);

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->pipeline['decision']['large_change_lines'])->toBe(1500);
});

/**
 * Gives the deep job setup runner servers that answer and hold a ready copy of the repository.
 *
 * @return ArrayObject<string, HostReading> the readings; remove one to make its server stop answering
 */
function deepJobRunners(array $setup, string ...$names): ArrayObject
{
    $readings = new ArrayObject;
    test()->partialMock(SandboxServers::class)->shouldReceive('reading')
        ->andReturnUsing(fn (string $server): ?HostReading => $readings[$server] ?? null);
    app(IncusSandboxManager::class)->shouldReceive('isTemplateUpToDate')->andReturn(true);
    $setup['repository']->update(['sandbox_snapshot' => 'yak-tpl-widgets/ready-v1']);

    foreach ($names as $name) {
        $readings[$name] = new HostReading(now()->getTimestamp(), 64 * 1024 ** 3, 48 * 1024 ** 3, 1.0, 10, 10, 100);
        SandboxServer::factory()->create(['name' => $name]);
        SandboxTemplateCopy::factory()->ready()->create([
            'server' => $name,
            'repository_id' => $setup['repository']->id,
            'source' => 'yak-tpl-widgets/ready-v1',
            'version' => '1',
            'container' => TemplateCopies::containerName('yak-tpl-widgets', '1', $setup['repository']->id),
        ]);
    }

    return $readings;
}

/** One try of the job, as the queue starts it: a new job object on the task as it is stored. */
function deepJobTry(array $setup): RunYakReviewJob
{
    $job = new RunYakReviewJob($setup['task']->fresh());
    $job->withFakeQueueInteractions();
    $job->handle($setup['agent']);

    return $job;
}

function deepJobIncusTimeout(): never
{
    $process = new SymfonyProcess(['incus', 'exec', 'token-value']);
    $process->setTimeout(60);

    throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
}

/** Nobody hears of the lost server, and the task waits for its next try without a place. */
function expectDeepJobWaitsAgain(array $setup, RunYakReviewJob $job, string $reason): void
{
    $task = $setup['task']->fresh();

    expect($task->status)->toBe(TaskStatus::Pending)
        // The run that lost its server counts, unlike a wait.
        ->and($task->attempts)->toBe(1)
        ->and($task->sandbox_host)->toBeNull()
        ->and($task->error_log)->toBeNull()
        ->and($setup['state']->comments)->toBe([])
        ->and($setup['state']->checkCreates)->toHaveCount(1)
        ->and(array_filter($setup['state']->checkUpdates, fn (array $update): bool => ($update[3]['status'] ?? null) === 'completed'))->toBe([])
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', "{$reason} The review starts again on another server.")->count())->toBe(1)
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'like', '%failed%')->count())->toBe(0);
    Queue::assertNotPushed(SendNotificationJob::class);
    $job->assertReleased(5);
}

it('runs the review on the chosen runner and gives its sandbox the name of that server', function () {
    $setup = deepJobSetup();
    deepJobRunners($setup, 'runner-1');

    deepJobTry($setup);

    expect($setup['state']->servers)->toBe(['runner-1'])
        ->and($setup['agent']->calls[0]->containerName)->toBe('runner-1:yak-task-' . $setup['task']->id)
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('waits without a trace when no server has a place', function () {
    $setup = deepJobSetup();
    config()->set('yak.sandbox.one_shot_places', 1);
    YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);

    $job = deepJobTry($setup);

    $task = $setup['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($task->sandbox_host)->toBeNull()
        ->and($task->started_at)->toBeNull()
        ->and($setup['state']->servers)->toBe([])
        ->and($setup['state']->checkCreates)->toBe([])
        ->and(TaskRun::where('yak_task_id', $task->id)->count())->toBe(0)
        ->and(TaskLog::where('yak_task_id', $task->id)->count())->toBe(0);
    $job->assertReleased(30);
});

it('waits in the queue without a claim or a request while no server has a place', function () {
    $setup = deepJobSetup();
    app()->forgetInstance(GitHubAppService::class);
    Http::preventStrayRequests();
    config()->set('yak.sandbox.one_shot_places', 1);
    $running = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);
    $before = $setup['task']->fresh()->getAttributes();
    $try = function () use ($setup): array {
        $job = new RunYakReviewJob($setup['task']->fresh());
        $job->withFakeQueueInteractions();
        // The check of the repository on GitHub has its own tests.
        $middleware = array_filter($job->middleware(), fn (object $step): bool => ! $step instanceof EnsureRepoReady);
        $isReached = false;
        (new Pipeline(app()))->send($job)->through($middleware)->then(function () use (&$isReached): void {
            $isReached = true;
        });

        return [$job, $isReached];
    };

    [$job, $isReached] = $try();
    $job->assertReleased(30);
    expect($isReached)->toBeFalse()
        ->and($setup['task']->fresh()->getAttributes())->toBe($before)
        ->and(array_map(get_class(...), (new RunYakReviewJob($setup['task']))->middleware()))
        ->toBe([PausesDuringDrain::class, WaitsForReviewPlace::class, ClaimsTaskAtomically::class, EnsureRepoReady::class]);
    Http::assertNothingSent();

    $running->delete();
    [$job, $isReached] = $try();
    $job->assertNotReleased();
    expect($isReached)->toBeTrue();
});

it('drops the job of a cancelled review also while no server has a place', function () {
    $setup = deepJobSetup();
    config()->set('yak.sandbox.one_shot_places', 0);
    $setup['task']->forceFill(['status' => TaskStatus::Cancelled])->saveQuietly();
    $isPassed = false;

    (new WaitsForReviewPlace)->handle(new RunYakReviewJob($setup['task']->fresh()), function () use (&$isPassed): void {
        $isPassed = true;
    });

    expect($isPassed)->toBeTrue();
});

it('gives the agent only the time that the start of the sandbox left', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'onCreate' => function (): void {
        test()->travel(2)->minutes();
    }]);
    $this->freezeSecond();

    deepJobTry($setup);

    expect($setup['agent']->calls[0]->timeoutSeconds)->toBe(3300);
});

it('runs the review again elsewhere when its sandbox cannot be made on a runner', function (SandboxCommandFailed $failure, string $reason, bool $isPaused) {
    $setup = deepJobSetup(['onCreate' => fn (string $server) => $server === 'runner-1' ? throw $failure : null]);
    deepJobRunners($setup, 'runner-1');
    Queue::fake([AddReviewGraphicsJob::class, SendNotificationJob::class]);

    expectDeepJobWaitsAgain($setup, deepJobTry($setup), $reason);
    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBe($isPaused);

    deepJobTry($setup);

    expect($setup['state']->servers)->toBe(['runner-1', 'local'])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
})->with([
    'the server is at fault' => [fn () => new SandboxNotCreated('The sandbox could not be made on runner-1.'), 'The sandbox could not be made on runner-1.', true],
    'no usable copy' => [fn () => new SandboxNotCreated('No template copy.', isServerFault: false), 'The sandbox could not be made on runner-1.', false],
    'no answer' => [fn () => SandboxServerUnreachable::named('runner-1'), 'runner-1 stopped answering.', false],
]);

it('keeps the real reason of a sandbox that cannot be made on the main server', function () {
    $setup = deepJobSetup(['onCreate' => fn () => throw new SandboxNotCreated('The variable could not be set.')]);

    deepJobTry($setup);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($setup['task']->fresh()->error_log)->toBe('The variable could not be set.');
});

it('runs a review whose git fails on a runner again, and fails it on the main server with the real reason', function () {
    $setup = deepJobSetup(['onRun' => fn (string $container, string $command) => str_contains($command, 'git checkout') ? Process::result(errorOutput: 'no such commit', exitCode: 128) : null]);
    deepJobRunners($setup, 'runner-1');
    Queue::fake([AddReviewGraphicsJob::class, SendNotificationJob::class]);

    expectDeepJobWaitsAgain($setup, deepJobTry($setup), 'The review could not run on runner-1.');
    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();

    deepJobTry($setup);

    expect($setup['state']->servers)->toBe(['runner-1', 'local'])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($setup['task']->fresh()->error_log)->toBe('Could not check out the review head commit.');
    Queue::assertPushed(SendNotificationJob::class);
});

it('keeps the command line of a runner that hangs out of every record', function () {
    $setup = deepJobSetup(['onRun' => fn (string $container, string $command) => str_starts_with($container, 'runner-1:') ? deepJobIncusTimeout() : null]);
    deepJobRunners($setup, 'runner-1');

    deepJobTry($setup);

    $task = $setup['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and(TaskRun::where('yak_task_id', $task->id)->sole()->error_message)->toBe('A command on runner-1 did not finish.')
        ->and(TaskLog::where('yak_task_id', $task->id)->get()->toJson())->not->toContain('token-value');
});

it('ends on the main server after both runners are lost, and records each lost run', function () {
    $setup = deepJobSetup(['queueDeep' => false, 'deepEnabled' => false]);
    deepJobRunners($setup, 'runner-1', 'runner-2');
    $agent = (new FakeAgentRunner)
        ->queueException(SandboxServerUnreachable::named('runner-1'))
        ->queueException(SandboxServerUnreachable::named('runner-2'))
        ->queueResult(deepJobAgentResult('s-fast'));
    $setup['agent'] = $agent;

    deepJobTry($setup)->assertReleased(5);
    deepJobTry($setup)->assertReleased(5);
    deepJobTry($setup)->assertNotReleased();

    expect($setup['state']->servers)->toBe(['runner-1', 'runner-2', 'local'])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success)
        ->and($setup['state']->reviews)->toHaveCount(1)
        ->and(TaskRun::where('yak_task_id', $setup['task']->id)->orderBy('id')->pluck('error_subtype')->all())->toBe(['sandbox_server_lost', 'sandbox_server_lost', null]);
});

it('throws an answer away when the server is gone before the first review is posted', function (bool $isError) {
    Sleep::fake();
    Sleep::syncWithCarbon();
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    $readings = deepJobRunners($setup, 'runner-1');
    Queue::fake([AddReviewGraphicsJob::class, SendNotificationJob::class]);
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->once()->andReturnUsing(function (AgentRunRequest $request) use ($readings, $isError): AgentRunResult {
        $readings->offsetUnset('runner-1');

        return deepJobAgentResult('s-fast', $isError);
    });

    $job = new RunYakReviewJob($setup['task']->fresh());
    $job->withFakeQueueInteractions();
    $job->handle($agent);

    $task = $setup['task']->fresh();
    expect($setup['state']->reviews)->toBe([])
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and((float) $task->cost_usd)->toBe(0.25);
    Queue::assertNotPushed(SendNotificationJob::class);
    $job->assertReleased(5);

    deepJobTry($setup);

    expect($setup['state']->servers)->toBe(['runner-1', 'local'])
        ->and($setup['state']->reviews)->toHaveCount(1);
})->with(['a review' => [false], 'an error' => [true]]);

it('runs only the deep review again when its server fails after the first review is posted', function (array $options) {
    $setup = deepJobSetup($options);
    deepJobRunners($setup, 'runner-1');
    Queue::fake([AddReviewGraphicsJob::class, SendNotificationJob::class]);

    $job = deepJobTry($setup);

    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    expect($setup['state']->reviews)->toHaveCount(1)
        ->and($review->deep_review['status'])->toBe('pending')
        ->and($review->pipeline)->not->toHaveKey('deep')
        ->and($setup['state']->statusEdits)->toBe([])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Pending);
    $job->assertReleased(5);
    expect($setup['state']->comments)->toBe([])
        ->and(TaskLog::where('yak_task_id', $setup['task']->id)->where('message', 'like', '%failed%')->count())->toBe(0);

    $setup['agent'] = (new FakeAgentRunner)->queueResult(deepJobAgentResult('s-deep', summary: deepJobResultJson()));
    deepJobTry($setup);

    // The second one is the deep review itself: the first review is on GitHub exactly once.
    expect($setup['state']->servers)->toBe(['runner-1', 'local'])
        ->and($setup['agent']->calls)->toHaveCount(1)
        ->and($setup['agent']->calls[0]->agents)->not->toBe([])
        ->and($setup['state']->reviews)->toHaveCount(2)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review)->toMatchArray(['status' => 'done', 'fast_github_review_id' => 7001])
        ->and($setup['state']->checkCreates)->toHaveCount(1)
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
})->with([
    'the run is lost' => [fn () => ['deepAgent' => SandboxServerUnreachable::named('runner-1')]],
    'the sandbox gives no address' => [fn () => ['deepAgent' => new RuntimeException('The sandbox has no IPv4 address on eth0')]],
    'git fails on a server that still looks reachable' => [fn () => ['onRun' => fn (string $container, string $command) => str_starts_with($container, 'runner-1:') && str_contains($command, 'git reset --hard') ? Process::result(exitCode: 1) : null]],
    // The first review reads files too, so only the read after the deep agent hangs.
    'the server hangs while the deep review is posted' => [function () {
        $isPrepared = false;

        return ['onRun' => function (string $container, string $command) use (&$isPrepared) {
            $isPrepared = $isPrepared || str_contains($command, 'git reset --hard');

            return $isPrepared && str_starts_with($container, 'runner-1:') && str_contains($command, 'git show') ? deepJobIncusTimeout() : null;
        }, 'reply' => str_replace('"suggestion":null', '"suggestion":"```original\nold\n```\n```suggestion\nnew\n```"', deepJobResultJson())];
    }],
]);

it('keeps an error of the deep review itself on a runner a failure', function () {
    $setup = deepJobSetup(['reply' => 'No result.']);
    deepJobRunners($setup, 'runner-1');

    deepJobTry($setup)->assertNotReleased();

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('failed')
        ->and($setup['state']->comments)->toHaveCount(1);
});

it('does not run a review again when the answer of the agent on a runner cannot be read', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    deepJobRunners($setup, 'runner-1');
    $this->mock(ReviewOutputParser::class)->shouldReceive('parse')->andThrow(new RuntimeException('No JSON in the answer.'));

    deepJobTry($setup)->assertNotReleased();

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($setup['task']->fresh()->error_log)->toBe('No JSON in the answer.');
});

it('does not run a deep review again when Claude refuses the login on a runner', function () {
    $setup = deepJobSetup(['deepAgent' => new ClaudeAuthException('token expired')]);
    deepJobRunners($setup, 'runner-1');

    deepJobTry($setup)->assertNotReleased();

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['failure'])->toBe('Claude could not sign in.');
});

it('never puts a cancelled task back in the queue', function (?string $runner, Closure $failure) {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    deepJobRunners($setup, ...array_filter([$runner]));
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->once()->andReturnUsing(function () use ($setup, $failure): never {
        YakTask::whereKey($setup['task']->id)->update(['status' => TaskStatus::Cancelled]);

        throw $failure();
    });

    $job = new RunYakReviewJob($setup['task']->fresh());
    $job->withFakeQueueInteractions();
    $job->handle($agent);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(TaskLog::where('yak_task_id', $setup['task']->id)->where('message', 'like', '%starts again%')->count())->toBe(0);
    $job->assertNotReleased();
})->with([
    'a lost runner' => ['runner-1', fn () => SandboxServerUnreachable::named('runner-1')],
    'a busy account' => [null, fn () => new AccountSlotUnavailable('busy')],
]);

it('posts nothing for a review that was cancelled while its agent finished', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->once()->andReturnUsing(function () use ($setup): AgentRunResult {
        YakTask::whereKey($setup['task']->id)->update(['status' => TaskStatus::Cancelled]);

        return deepJobAgentResult('s-fast');
    });
    $setup['agent'] = $agent;

    deepJobTry($setup)->assertNotReleased();

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($setup['state']->reviews)->toBe([]);
});

/** What a re-run does to a cancelled review, up to the point where its own job runs or still waits. */
function deepJobRerun(array $setup, bool $isRunning = true): void
{
    PrReview::where('yak_task_id', $setup['task']->id)->delete();
    YakTask::whereKey($setup['task']->id)->update([
        'status' => $isRunning ? TaskStatus::Running : TaskStatus::Pending,
        'started_at' => $isRunning ? now()->addMinute() : null,
        'context' => json_encode(['pr_number' => 42, 'head_sha' => 'newer']),
    ]);
}

it('leaves a review alone that was cancelled and run again while the old agent finished', function (bool $isRunning, Closure $answer) {
    $destroyed = new ArrayObject;
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false, 'onDestroy' => fn () => $destroyed->append(true)]);
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->once()->andReturnUsing(function () use ($setup, $isRunning, $answer): AgentRunResult {
        deepJobRerun($setup, $isRunning);

        return $answer();
    });
    $setup['agent'] = $agent;

    deepJobTry($setup)->assertNotReleased();

    $task = $setup['task']->fresh();
    expect($task->status)->toBe($isRunning ? TaskStatus::Running : TaskStatus::Pending)
        ->and(json_decode($task->context, true))->toBe(['pr_number' => 42, 'head_sha' => 'newer'])
        ->and($task->error_log)->toBeNull()
        ->and($setup['state']->reviews)->toBe([])
        // The newer run has a sandbox of the same name.
        ->and($destroyed)->toHaveCount($isRunning ? 0 : 1);
})->with([
    'the new run works' => [true],
    'the new run waits' => [false],
])->with([
    'the agent answers' => [fn () => deepJobAgentResult('s-fast')],
    'the agent fails' => [fn () => throw new RuntimeException('The stream ended.')],
]);

/** The agent answers the first review; the callback runs in place of the deep one. */
function deepJobTryWithDeepAgent(array $setup, Closure $deepAgent): RunYakReviewJob
{
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->twice()->andReturnUsing(fn (AgentRunRequest $request): AgentRunResult => $request->agents === [] ? deepJobAgentResult('s-fast') : $deepAgent());
    $setup['agent'] = $agent;

    return deepJobTry($setup);
}

it('posts no deep review for a review that was cancelled while the deep agent finished', function () {
    $setup = deepJobSetup();

    deepJobTryWithDeepAgent($setup, function () use ($setup): AgentRunResult {
        YakTask::whereKey($setup['task']->id)->update(['status' => TaskStatus::Cancelled]);

        return deepJobAgentResult('s-deep', summary: deepJobResultJson());
    })->assertNotReleased();

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($setup['state']->reviews)->toHaveCount(1);
});

it('says nothing about a deep review that was cancelled and run again while its agent finished', function () {
    $setup = deepJobSetup();

    deepJobTryWithDeepAgent($setup, function () use ($setup): AgentRunResult {
        deepJobRerun($setup);

        return deepJobAgentResult('s-deep', summary: deepJobResultJson());
    })->assertNotReleased();

    $task = $setup['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Running)
        ->and(json_decode($task->context, true))->toBe(['pr_number' => 42, 'head_sha' => 'newer'])
        ->and($setup['state']->reviews)->toHaveCount(1)
        ->and($setup['state']->comments)->toBe([]);
});

it('throws the deep answer away when the server is gone before it is posted', function () {
    Sleep::fake();
    Sleep::syncWithCarbon();
    $setup = deepJobSetup();
    $readings = deepJobRunners($setup, 'runner-1');

    $job = deepJobTryWithDeepAgent($setup, function () use ($readings): AgentRunResult {
        $readings->offsetUnset('runner-1');

        return deepJobAgentResult('s-deep', summary: deepJobResultJson());
    });

    expect($setup['state']->reviews)->toHaveCount(1)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('pending')
        ->and(TaskRun::where('yak_task_id', $setup['task']->id)->where('kind', TaskRunKind::ReviewDeep)->sole()->error_subtype)->toBe('sandbox_server_lost');
    $job->assertReleased(5);
});

it('ends the deep review of a cancelled task on a runner instead of leaving it waiting', function () {
    $setup = deepJobSetup();
    deepJobRunners($setup, 'runner-1');

    $job = deepJobTryWithDeepAgent($setup, function () use ($setup): never {
        YakTask::whereKey($setup['task']->id)->update(['status' => TaskStatus::Cancelled]);

        throw new SandboxCommandFailed('The agent runner exited.');
    });

    expect(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('failed');
    $job->assertNotReleased();
});

it('never posts a deep review twice when something fails after it is posted', function () {
    $setup = deepJobSetup();
    deepJobRunners($setup, 'runner-1');
    $calls = 0;
    $this->mock(FirstReviewStatus::class)->shouldReceive('finish')->andReturnUsing(function () use (&$calls): void {
        if (++$calls === 1) {
            deepJobIncusTimeout();
        }
    });

    deepJobTry($setup)->assertNotReleased();

    expect($setup['state']->reviews)->toHaveCount(2)
        ->and(PrReview::where('yak_task_id', $setup['task']->id)->sole()->deep_review['status'])->toBe('done');
});

it('runs a review again whose lost runner also hangs when its sandbox is removed', function () {
    $setup = deepJobSetup(['onDestroy' => fn () => deepJobIncusTimeout(), 'queueDeep' => false]);
    $setup['agent'] = (new FakeAgentRunner)->queueException(SandboxServerUnreachable::named('runner-1'));
    deepJobRunners($setup, 'runner-1');

    deepJobTry($setup)->assertReleased(5);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Pending);
});

it('tries each runner once, also when the losses are more than an hour apart', function () {
    $setup = deepJobSetup(['queueDeep' => false, 'deepEnabled' => false]);
    deepJobRunners($setup, 'runner-1', 'runner-2', 'runner-3');
    $setup['agent'] = (new FakeAgentRunner)
        ->queueException(SandboxServerUnreachable::named('runner-1'))
        ->queueException(SandboxServerUnreachable::named('runner-2'))
        ->queueException(SandboxServerUnreachable::named('runner-3'))
        ->queueResult(deepJobAgentResult('s-fast'));

    foreach (range(1, 4) as $try) {
        deepJobTry($setup);
        $this->travel(50)->minutes();
    }

    expect($setup['state']->servers)->toBe(['runner-1', 'runner-2', 'runner-3', 'local'])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('waits for the full main server after its only runner is lost', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    $setup['agent'] = (new FakeAgentRunner)->queueException(SandboxServerUnreachable::named('runner-1'))->queueResult(deepJobAgentResult('s-fast'));
    deepJobRunners($setup, 'runner-1');
    config()->set('yak.sandbox.one_shot_places', 1);
    $other = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);

    deepJobTry($setup)->assertReleased(5);
    $this->travel(2)->hours();
    deepJobTry($setup)->assertReleased(30);
    $other->update(['status' => TaskStatus::Success]);
    deepJobTry($setup);

    expect($setup['state']->servers)->toBe(['runner-1', 'local'])
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
});

it('waits out a short gap after the answer and posts the review with one agent run each', function (int $gapSeconds) {
    $this->freezeSecond();
    Sleep::fake();
    Sleep::syncWithCarbon();
    $setup = deepJobSetup();
    $readings = deepJobRunners($setup, 'runner-1');
    $reading = $readings['runner-1'];
    $backAt = null;
    // The server goes silent as each agent answers.
    $goSilent = function (AgentRunResult $result) use ($readings, &$backAt, $gapSeconds): AgentRunResult {
        $readings->offsetUnset('runner-1');
        $backAt = now()->addSeconds($gapSeconds);

        return $result;
    };
    Sleep::whenFakingSleep(function () use (&$backAt, $readings, $reading): void {
        if (now() >= $backAt) {
            $readings['runner-1'] = $reading;
        }
    });
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->twice()->andReturnUsing(fn (AgentRunRequest $request): AgentRunResult => $goSilent(
        $request->agents === [] ? deepJobAgentResult('s-fast') : deepJobAgentResult('s-deep', summary: deepJobResultJson()),
    ));
    $setup['agent'] = $agent;

    deepJobTry($setup)->assertNotReleased();

    expect($setup['state']->servers)->toBe(['runner-1'])
        ->and($setup['state']->reviews)->toHaveCount(2)
        ->and($setup['task']->fresh()->status)->toBe(TaskStatus::Success);
})->with(['one failed read' => [1], 'a gap of 100 seconds' => [100]]);

it('ends a review that waited too long for a place, and tells it once', function () {
    $setup = deepJobSetup(['queueDeep' => false]);
    Queue::fake([SendNotificationJob::class]);
    $setup['task']->update(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);

    (new RunYakReviewJob($setup['task']->fresh()))->failed(new MaxAttemptsExceededException('App\Jobs\RunYakReviewJob has been attempted too many times.'));
    (new RunYakReviewJob($setup['task']->fresh()))->failed(new MaxAttemptsExceededException('again'));

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($setup['task']->fresh()->error_log)->toBe('The review waited too long for its turn and was stopped. Run it again.')
        ->and(TaskLog::where('yak_task_id', $setup['task']->id)->where('message', 'Review failed')->count())->toBe(1);
    Queue::assertPushedTimes(SendNotificationJob::class, 1);
});

it('leaves a review that was queued again waiting when its old job fails', function () {
    $setup = deepJobSetup(['queueDeep' => false]);

    (new RunYakReviewJob($setup['task']->fresh()))->failed(new RuntimeException('Repository has no workspace yet; setup started.'));

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Pending);
});

it('leaves a task alone when a failed copy of the job is not the one it waits for', function (TaskStatus $status, string $uuid) {
    $setup = deepJobSetup(['queueDeep' => false]);
    $setup['task']->update(['status' => $status, 'queue_job_uuid' => 'newer-job']);
    $queued = mock(QueuedJob::class)->shouldIgnoreMissing();
    $queued->shouldReceive('uuid')->andReturn($uuid);

    (new RunYakReviewJob($setup['task']->fresh()))->setJob($queued)->failed(new MaxAttemptsExceededException('retry window over'));

    expect($setup['task']->fresh()->status)->toBe($status);
})->with([
    'another copy runs it' => [TaskStatus::Running, 'newer-job'],
    'a newer job waits' => [TaskStatus::Pending, 'older-job'],
]);

it('never puts the newer run of a task back in the queue', function () {
    $setup = deepJobSetup(['deepEnabled' => false, 'queueDeep' => false]);
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->once()->andReturnUsing(function () use ($setup): never {
        YakTask::whereKey($setup['task']->id)->update(['started_at' => now()->addMinutes(10), 'sandbox_host' => 'runner-9']);

        throw new AccountSlotUnavailable('busy');
    });
    $setup['agent'] = $agent;

    deepJobTry($setup)->assertNotReleased();

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Running)
        ->and($setup['task']->fresh()->sandbox_host)->toBe('runner-9');
});

it('goes back to the queue when the choice of a server fails', function () {
    Exceptions::fake();
    $setup = deepJobSetup();
    $this->mock(SandboxPlacement::class)->shouldReceive('placeReview')->andThrow(new RuntimeException('Redis went away'));

    deepJobTry($setup)->assertReleased(30);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Pending);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Redis went away');
});

it('goes back to the queue also when the lost server cannot be marked', function () {
    Exceptions::fake();
    $setup = deepJobSetup();
    $placement = $this->mock(SandboxPlacement::class);
    $placement->shouldReceive('placeReview')->andReturn('runner-1');
    $placement->shouldReceive('avoid')->andThrow(new RuntimeException('Redis went away'));
    $setup['agent'] = (new FakeAgentRunner)->queueException(SandboxServerUnreachable::named('runner-1'));

    deepJobTry($setup)->assertReleased(5);

    expect($setup['task']->fresh()->status)->toBe(TaskStatus::Pending);
});

it('keeps the word of the person who resumed a held deep review for its next try', function (Closure $failure) {
    $setup = deepJobSetup(['deepAgent' => new AccountSlotUnavailable('busy')]);
    deepJobRunners($setup, 'runner-1');
    deepJobTry($setup);
    $review = PrReview::where('yak_task_id', $setup['task']->id)->sole();
    $review->update(['deep_review' => [...$review->deep_review, 'usage_override' => true]]);
    deepJobAccountAt(0.99, CarbonImmutable::now()->addHours(2));

    $setup['agent'] = (new FakeAgentRunner)->queueException($failure())->queueResult(deepJobAgentResult('s-deep', summary: deepJobResultJson()));
    deepJobTry($setup);
    expect($review->fresh()->deep_review)->toMatchArray(['status' => 'pending', 'usage_override' => true]);

    deepJobTry($setup);
    expect($review->fresh()->deep_review['status'])->toBe('done');
})->with([
    'a lost runner' => [fn () => SandboxServerUnreachable::named('runner-1')],
    'a busy account' => [fn () => new AccountSlotUnavailable('busy')],
]);

it('logs only the class of an error on a runner', function () {
    $log = Log::spy();
    $log->shouldReceive('channel')->andReturnSelf();
    $exception = null;

    try {
        deepJobIncusTimeout();
    } catch (ProcessTimedOutException $exception) {
    }

    $fault = RunnerFault::from($exception, 'runner-1', false);

    expect($fault?->getPrevious())->toBeNull();
    $log->shouldHaveReceived('warning')->with('An error on a sandbox server stopped a review', ['server' => 'runner-1', 'exception' => ProcessTimedOutException::class]);
});
