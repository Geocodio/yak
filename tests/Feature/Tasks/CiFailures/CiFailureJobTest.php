<?php

use App\Ai\Agents\SameCauseCheck;
use App\Channels\GitHub\AppService;
use App\DataTransferObjects\CIBuildFailure;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Jobs\HandleCiJobFailureJob;
use App\Jobs\RunYakJob;
use App\Models\AutomationRun;
use App\Models\CiFailureClaim;
use App\Models\CiJobFailure;
use App\Models\ClaudeAccount;
use App\Models\FlakyTestClaim;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\Events\GitHubEventSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Ai;

beforeEach(function (): void {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99);
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main', 'ci_system' => 'github_actions']);
});

/**
 * GitHub for a whole run of the job. Every call after the run lookup notes in `$underLock` whether the repository lock was held.
 *
 * @param  array<string, mixed>  $options  run, isTag, excerpt, ancestor, author, error
 */
function tasksG3FailureGitHub(array $options = []): object
{
    $options += ['run' => [], 'isTag' => false, 'excerpt' => 'boom', 'ancestor' => true, 'author' => null, 'error' => null];
    $seen = new ArrayObject;
    Ai::fakeAgent(SameCauseCheck::class, fn (): array => ['same_cause' => true, 'reason' => 'same']);
    $github = test()->mock(AppService::class);
    $run = $github->shouldReceive('getWorkflowRun');
    $options['error'] !== null
        ? $run->andThrow($options['error'])
        : $run->andReturn($options['run'] + ['path' => '.github/workflows/ci.yml', 'name' => 'CI', 'event' => 'push', 'head_repository_full_name' => 'acme/widgets', 'head_sha' => 'x', 'head_branch' => 'main']);

    foreach ([
        'isTag' => $options['isTag'],
        'findOpenPullRequestForBranch' => null,
        'getJobLogExcerpt' => $options['excerpt'],
        'getBranchHeadSha' => 'default-head',
        'compareCommits' => ['status' => 'diverged', 'merge_base_sha' => 'merge-base'],
        'isAncestor' => $options['ancestor'],
        'findPullRequestForCommit' => $options['author'] === null ? null : ['number' => 3, 'title' => 't', 'url' => 'u', 'author' => $options['author']],
    ] as $method => $value) {
        $github->shouldReceive($method)->andReturnUsing(function () use ($seen, $method, $value): mixed {
            $lock = Cache::lock('ci-failure:acme/widgets', 30);
            $lock->get() ? $lock->release() : $seen->append($method);

            return $value;
        });
    }

    return $seen;
}

/** @param  array<string, mixed>  $job */
function tasksG3RunFailure(array $job = []): void
{
    static $jobId = 5000;
    $jobId++;

    (new HandleCiJobFailureJob(test()->repository->id, [
        'action' => 'completed',
        'workflow_job' => $job + [
            'id' => $jobId,
            'run_id' => 77,
            'name' => 'Static Analysis',
            'workflow_name' => 'CI',
            'conclusion' => 'failure',
            'head_branch' => 'main',
            'head_sha' => "sha-{$jobId}",
            'html_url' => "https://github.com/acme/widgets/actions/runs/77/job/{$jobId}",
            'completed_at' => now()->toIso8601String(),
            'steps' => [['name' => 'Checkout', 'conclusion' => 'success'], ['name' => 'Run phpstan', 'conclusion' => 'failure']],
        ],
        'sender' => ['login' => 'octocat', 'type' => 'User'],
    ]))->handle(app(AppService::class));
}

/** @param  array<string, mixed>  $attributes */
function tasksG3FixTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create(['repo' => 'acme/widgets', 'source' => 'ci-failure', 'status' => TaskStatus::Running, 'pr_url' => null, ...$attributes]);
}

/** The tasks the job opened itself. */
function tasksG3Opened(): int
{
    return AutomationRun::query()->count();
}

it('records nothing for a run from a fork, from an outsider event or on a tag', function (array $github, ?string $kind): void {
    tasksG3FailureGitHub($github);

    tasksG3RunFailure(['head_branch' => 'v1.2.0']);

    expect(CiJobFailure::count())->toBe(0)
        ->and(tasksG3Opened())->toBe(0)
        ->and(Observation::pluck('kind')->all())->toBe($kind === null ? [] : [$kind]);
    if ($kind !== null) {
        expect(Observation::sole()->reference_url)->toStartWith('https://github.com/acme/widgets/actions/runs/77/job/');
    }
})->with([
    'fork' => [['run' => ['head_repository_full_name' => 'someone/widgets']], 'ci_failure.fork_run'],
    'issue comment' => [['run' => ['event' => 'issue_comment']], 'ci_failure.untrusted_event'],
    'issues' => [['run' => ['event' => 'issues']], 'ci_failure.untrusted_event'],
    'pull request target' => [['run' => ['event' => 'pull_request_target']], 'ci_failure.untrusted_event'],
    'tag' => [['isTag' => true], null],
]);

it('opens a fix task with context, claim and observation for a red default branch', function (): void {
    $underLock = tasksG3FailureGitHub(['author' => 'Jane Dev']);
    CiFailureClaim::factory()->create(['job_name' => 'Other Job', 'fix_merge_sha' => 'fixsha']);

    tasksG3RunFailure(['id' => 900, 'head_sha' => 'sha-900']);

    $task = YakTask::sole();
    $context = json_decode($task->context, true);

    expect($task->description)->toBe('Fix CI: Static Analysis failing on main')
        ->and($task->mode->value)->toBe('fix')
        ->and($task->responsible_name)->toBe('Jane Dev')
        ->and($context['job_name'])->toBe('Static Analysis')
        ->and($context['workflow_name'])->toBe('CI')
        ->and($context['workflow_path'])->toBe('.github/workflows/ci.yml')
        ->and($context['failures'][0])->toMatchArray(['branch' => 'main', 'head_sha' => 'sha-900', 'failed_step' => 'Run phpstan', 'log_excerpt' => 'boom'])
        ->and(CiJobFailure::sole())->toMatchArray(['repo' => 'acme/widgets', 'run_id' => 77, 'job_id' => 900, 'actor_login' => 'octocat', 'test_names' => null])
        ->and(CiFailureClaim::where('yak_task_id', $task->id)->sole())->toMatchArray(['workflow_path' => '.github/workflows/ci.yml', 'job_name' => 'Static Analysis', 'test_class' => null])
        ->and(Observation::sole())->kind->toBe('ci_failure.task_created')->yak_task_id->toBe($task->id)
        ->and(Observation::sole()->metadata)->toMatchArray(['branch' => 'main', 'commit_sha' => 'sha-900', 'failed_step' => 'Run phpstan', 'evidence' => 'default_branch'])
        ->and(AutomationRun::sole()->automation->built_in)->toBe('ci-failure')
        ->and($underLock->getArrayCopy())->toBe([]);

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job): bool => $job->task->is($task));
});

it('carries the attempt count and outcome of an earlier claim to the claim of the new task', function (): void {
    tasksG3FailureGitHub();
    CiFailureClaim::factory()->create(['job_name' => 'Static Analysis', 'last_outcome' => 'cannot_fix', 'attempt_count' => 2, 'blocked_until' => now()->subMinute()]);

    tasksG3RunFailure();

    expect(CiFailureClaim::where('yak_task_id', YakTask::sole()->id)->sole())->attempt_count->toBe(2)->last_outcome->toBe('cannot_fix');
});

it('keeps one failure row for a redelivered job and records no job that never ran', function (): void {
    tasksG3FailureGitHub();

    tasksG3RunFailure(['needs' => ['build'], 'steps' => []]);
    expect(CiJobFailure::count())->toBe(0);

    tasksG3RunFailure(['id' => 901, 'head_branch' => 'feature/a']);
    tasksG3RunFailure(['id' => 901, 'head_branch' => 'feature/a']);
    // A job that failed without a step, and without needing another job, did run.
    tasksG3RunFailure(['id' => 902, 'head_branch' => 'feature/a', 'steps' => [], 'html_url' => '']);

    expect(CiJobFailure::pluck('job_id')->all())->toBe([901, 902])
        ->and(CiJobFailure::where('job_id', 902)->value('job_url'))->toBe('https://github.com/acme/widgets/actions/runs/77/job/902')
        ->and(tasksG3Opened())->toBe(0)
        ->and(Observation::count())->toBe(0);
});

it('opens one task when ten branches fail, without a GitHub call under the lock', function (): void {
    $underLock = tasksG3FailureGitHub();
    CiFailureClaim::factory()->create(['job_name' => 'Other Job', 'fix_merge_sha' => 'fixsha']);

    foreach (range(1, 10) as $number) {
        tasksG3RunFailure(['head_branch' => "feature/{$number}"]);
    }

    expect(tasksG3Opened())->toBe(1)
        ->and(CiJobFailure::count())->toBe(10)
        ->and(YakTask::sole()->description)->toBe('Fix CI: Static Analysis failing on 2 branches')
        ->and(Observation::where('kind', 'ci_failure.already_claimed')->count())->toBe(1)
        ->and(Observation::where('kind', 'ci_failure.already_claimed')->sole()->metadata)->toMatchArray(['branch' => 'feature/3', 'failed_step' => 'Run phpstan'])
        ->and(CiFailureClaim::where('yak_task_id', YakTask::sole()->id)->sole()->created_at)->not->toBeNull()
        ->and($underLock->getArrayCopy())->toBe([]);
});

it('names the advisories of the logs', function (): void {
    tasksG3FailureGitHub(['excerpt' => 'Found GHSA-cfgh-2345-jmpq and CVE-2026-12345 and GHSA-cfgh-2345-jmpq']);

    tasksG3RunFailure();

    expect(json_decode(YakTask::sole()->context, true)['advisory_ids'])->toBe(['GHSA-cfgh-2345-jmpq', 'CVE-2026-12345'])
        ->and(YakTask::sole()->description)->toBe('Fix CI: Static Analysis (GHSA-cfgh-2345-jmpq, CVE-2026-12345)');
});

it('says why a failure that does not qualify was left alone', function (string $kind, array $job, Closure $arrange): void {
    tasksG3FailureGitHub(['ancestor' => false]);
    $arrange();

    tasksG3RunFailure($job);

    expect(tasksG3Opened())->toBe(0)
        ->and(Observation::sole())->kind->toBe($kind)->subject->toBe($job['name'] ?? 'Static Analysis')
        ->and(Observation::sole()->summary)->toStartWith(($job['name'] ?? 'Static Analysis') . ' failed on ' . $job['head_branch'] . '. ');
})->with([
    'shared parent' => ['ci_failure.shared_parent', ['head_branch' => 'feature/b'], fn () => CiJobFailure::factory()->create(['branch' => 'feature/a', 'repo' => 'acme/widgets', 'job_name' => 'Static Analysis', 'failed_step' => 'Run phpstan'])],
    'lone default branch test job' => ['ci_failure.deferred_to_flaky_scan', ['head_branch' => 'main', 'name' => 'Test (Main)'], fn () => null],
]);

it('records the failure but opens no task while the automation is turned off', function (): void {
    tasksG3FailureGitHub();
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::CiFailures, false);

    tasksG3RunFailure();

    expect(CiJobFailure::count())->toBe(1)
        ->and(tasksG3Opened())->toBe(0)
        ->and(Observation::where('kind', 'ci_failure.turned_off')->sole()->summary)->toBe('Static Analysis is failing, but "Fix CI failures" is off on the Automations page.');

    app(BuiltInAutomations::class)->switch(BuiltInAutomation::CiFailures, true);
    tasksG3RunFailure();

    expect(tasksG3Opened())->toBe(1);
});

it('opens a task for an unrelated job while fewer tasks than the cap are working', function (): void {
    tasksG3FailureGitHub();
    $working = tasksG3FixTask();
    CiFailureClaim::factory()->create(['job_name' => 'Security Audit', 'yak_task_id' => $working->id]);
    // Two working tasks leave one place under the cap of three, so one wrongly counted task below fills it.
    tasksG3FixTask();
    tasksG3FixTask(['pr_url' => 'https://github.com/acme/widgets/pull/1']);
    tasksG3FixTask(['repo' => 'other']);
    tasksG3FixTask(['source' => 'manual']);
    foreach (range(1, 3) as $ignored) {
        tasksG3FixTask(['status' => TaskStatus::AwaitingClarification, 'thread_id' => Thread::factory()->closed()]);
    }

    tasksG3RunFailure();

    expect(tasksG3Opened())->toBe(1)
        ->and(Observation::where('kind', 'ci_failure.task_in_flight')->count())->toBe(0);
});

it('claims nothing once as many tasks as the cap are working', function (?int $cap): void {
    tasksG3FailureGitHub();
    if ($cap !== null) {
        app(BuiltInAutomations::class)->row(BuiltInAutomation::CiFailures)->update(['guardrails' => ['open_at_once' => $cap]]);
    }
    $oldest = tasksG3FixTask();
    foreach (range(2, $cap ?? 3) as $ignored) {
        tasksG3FixTask();
    }

    tasksG3RunFailure();

    expect(tasksG3Opened())->toBe(0)
        ->and(CiFailureClaim::count())->toBe(0)
        ->and(Observation::sole())->kind->toBe('ci_failure.task_in_flight')->yak_task_id->toBe($oldest->id)
        ->and(Observation::sole()->summary)->toBe('Static Analysis is failing, but Yak is already fixing ' . ($cap ?? 3) . ' other CI failures.');
})->with(['default of three' => [null], 'guardrail of the automation' => [2]]);

it('queues an in-flight task that was never dispatched, once it is old enough', function (array $state, bool $isQueued): void {
    tasksG3FailureGitHub();
    $stuck = tasksG3FixTask(['status' => TaskStatus::Pending, ...$state]);
    tasksG3FixTask();
    tasksG3FixTask();

    tasksG3RunFailure();

    Queue::assertPushed(RunYakJob::class, $isQueued ? 1 : 0);
    expect($stuck->fresh()->dispatched_at !== null)->toBe($isQueued || ($state['dispatched_at'] ?? null) !== null);
})->with([
    'orphaned' => fn () => [['dispatched_at' => null, 'created_at' => now()->subMinutes(6)], true],
    'recent' => fn () => [['dispatched_at' => null, 'created_at' => now()->subMinutes(4)], false],
    'dispatched' => fn () => [['dispatched_at' => now()->subMinutes(10), 'created_at' => now()->subMinutes(20)], false],
]);

it('leaves a job alone that a live claim covers', function (array $claim, array $task, array $github, bool $isCovered): void {
    tasksG3FailureGitHub($github);
    $claimed = $task === [] ? null : tasksG3FixTask($task);
    CiFailureClaim::factory()->create(['job_name' => 'Static Analysis', 'yak_task_id' => $claimed?->id, ...$claim]);

    tasksG3RunFailure();
    tasksG3RunFailure();

    expect(tasksG3Opened())->toBe($isCovered ? 0 : 1)
        // Once an hour, however often the job fails.
        ->and(Observation::where('kind', 'ci_failure.already_claimed')->count())->toBe(1);
    if ($isCovered) {
        expect(Observation::sole()->yak_task_id)->toBe($claimed?->id);
    }
})->with([
    'open pull request' => [[], ['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/widgets/pull/5'], [], true],
    'blocked, although the branch has the fix' => fn () => [['blocked_until' => now()->addDay(), 'fix_merge_sha' => 'fixsha'], [], [], true],
    'branch without the merged fix' => [['fix_merge_sha' => 'fixsha'], [], ['ancestor' => false], true],
    'fix merged two days ago, claim older than the window' => fn () => [['fix_merge_sha' => 'fixsha', 'created_at' => now()->subDays(20)], ['status' => TaskStatus::Success, 'pr_url' => 'u', 'pr_merged_at' => now()->subDays(2)], ['ancestor' => false], true],
]);

it('opens a task when the claim no longer covers the failure', function (array $claim, array $task, array $github): void {
    tasksG3FailureGitHub($github);
    $claimed = $task === [] ? null : tasksG3FixTask($task);
    CiFailureClaim::factory()->create(['job_name' => 'Static Analysis', 'yak_task_id' => $claimed?->id, ...$claim]);

    tasksG3RunFailure();

    expect(tasksG3Opened())->toBe(1)
        ->and(Observation::where('kind', 'ci_failure.already_claimed')->count())->toBe(0);
})->with([
    'branch with the merged fix' => [['fix_merge_sha' => 'fixsha'], [], []],
    'fix merged longer ago than the window' => fn () => [['fix_merge_sha' => 'fixsha'], ['status' => TaskStatus::Success, 'pr_url' => 'u', 'pr_merged_at' => now()->subDays(20)], ['ancestor' => false]],
    'task waits in a closed thread' => fn () => [[], ['status' => TaskStatus::AwaitingClarification, 'thread_id' => Thread::factory()->closed()], []],
    'another workflow' => [['workflow_path' => '.github/workflows/other.yml', 'blocked_until' => '2030-01-01 00:00:00'], [], []],
]);

it('links a declined failure to the covering pull request, else to the job, built from the ids when the payload has no link', function (?string $pullRequest, string $expected): void {
    tasksG3FailureGitHub();
    CiFailureClaim::factory()->create(['job_name' => 'Static Analysis', 'blocked_until' => now()->addDay(), 'skipped_pr_url' => $pullRequest]);

    tasksG3RunFailure(['id' => 9001, 'html_url' => '']);

    expect(Observation::sole()->reference_url)->toBe($expected);
})->with([
    'job' => [null, 'https://github.com/acme/widgets/actions/runs/77/job/9001'],
    'pull request' => ['https://github.com/acme/widgets/pull/8', 'https://github.com/acme/widgets/pull/8'],
]);

/** A test failure on another branch, and a log that names the same test class. */
function tasksG3SharedTestFailure(): void
{
    tasksG3FailureGitHub(['excerpt' => "FAILED  Tests\\Feature\\FooTest > it works\n\nTests:  1 failed, 4 passed"]);
    CiJobFailure::factory()->create(['repo' => 'acme/widgets', 'branch' => 'feature/a', 'job_name' => 'Test (Main)', 'test_names' => [CIBuildFailure::normalizeTestName('Tests\\Feature\\FooTest > it works')]]);
}

it('claims a shared test failure by test class', function (): void {
    tasksG3SharedTestFailure();
    CiFailureClaim::factory()->create(['job_name' => 'Test (Main)', 'blocked_until' => now()->addDay()]);
    CiFailureClaim::factory()->create(['test_class' => 'Tests\\Feature\\OtherTest', 'blocked_until' => now()->addDay()]);

    tasksG3RunFailure(['name' => 'Test (Main)', 'head_branch' => 'feature/b']);

    expect(CiFailureClaim::where('yak_task_id', YakTask::sole()->id)->sole())->test_class->toBe('Tests\\Feature\\FooTest')->job_name->toBe('Test (Main)')
        ->and(CiJobFailure::latest('id')->first()->test_names)->toBe([CIBuildFailure::normalizeTestName('Tests\\Feature\\FooTest > it works')]);
});

it('declines a test failure that a claim on the same class or the flaky scan covers', function (Closure $claim, string $kind): void {
    tasksG3SharedTestFailure();
    $claim();

    tasksG3RunFailure(['name' => 'Test (Main)', 'head_branch' => 'feature/b']);

    expect(tasksG3Opened())->toBe(0)
        ->and(Observation::sole()->kind)->toBe($kind);
})->with([
    'ci-failure claim' => [fn () => CiFailureClaim::factory()->create(['job_name' => 'Test (Shard 2)', 'test_class' => 'Tests\\Feature\\FooTest', 'blocked_until' => now()->addDay()]), 'ci_failure.already_claimed'],
    'flaky test claim' => [fn () => FlakyTestClaim::create(['repo' => 'acme/widgets', 'test_class' => 'Tests\\Feature\\FooTest', 'skipped_pr_url' => 'https://github.com/acme/widgets/pull/8', 'created_at' => now()]), 'ci_failure.flaky_claimed'],
]);

it('opens nothing when the evidence was resolved while GitHub was asked', function (): void {
    tasksG3FailureGitHub();
    app(AppService::class)->shouldReceive('findPullRequestForCommit');
    $this->mock(GitHubEventSource::class)->shouldReceive('ciFailed')->once()->andReturnUsing(function (Repository $repository, CiJobFailure $failure): void {
        $failure->update(['resolved_at' => now()]);
    });

    tasksG3RunFailure();

    expect(tasksG3Opened())->toBe(0)
        ->and(CiFailureClaim::count())->toBe(0);
});

it('rethrows a failed run lookup for a retry', function (): void {
    tasksG3FailureGitHub(['error' => new RuntimeException('GitHub down')]);

    expect(fn () => tasksG3RunFailure())->toThrow(RuntimeException::class, 'GitHub down')
        ->and(CiJobFailure::count())->toBe(0);
});

it('keeps the task and its claim when the queue is down', function (): void {
    tasksG3FailureGitHub();
    $this->mock(AgentJobDispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));

    tasksG3RunFailure();

    expect(YakTask::sole()->dispatched_at)->not->toBeNull()
        ->and(CiFailureClaim::where('yak_task_id', YakTask::sole()->id)->count())->toBe(1);
});

it('deletes claims that were attached to a task after it was created', function (): void {
    $task = tasksG3FixTask(['created_at' => now()->subHour()]);
    $own = CiFailureClaim::factory()->create(['job_name' => 'Security Audit', 'yak_task_id' => $task->id, 'created_at' => $task->created_at]);
    CiFailureClaim::factory()->create(['job_name' => 'Static Analysis', 'yak_task_id' => $task->id, 'created_at' => now()]);

    (require database_path('migrations/2026_12_22_000001_delete_ci_failure_claims_attached_to_unrelated_tasks.php'))->up();

    expect(CiFailureClaim::pluck('id')->all())->toBe([$own->id]);
});
