<?php

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\LimitsConcurrentSetups;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\TaskLogger;
use App\Services\Threads\SetupScriptHash;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAgentRunner;
use Tests\Support\FakeSandboxManager;

/*
|--------------------------------------------------------------------------
| Successful Setup
|--------------------------------------------------------------------------
*/

test('successful setup transitions task to success and repo to ready', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_setup_ok',
        resultSummary: 'Repository environment set up successfully',
        costUsd: 3.00,
        numTurns: 20,
        durationMs: 180000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'test-repo',
        'path' => '/home/yak/repos/test-repo',
        'setup_status' => 'pending',
    ]);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'test-repo',
        'mode' => TaskMode::Setup,
        'source' => 'dashboard',
    ]);

    $job = new SetupYakJob($task);
    $job->handle($fake);

    $task->refresh();
    $repository->refresh();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->session_id)->toBe('sess_setup_ok')
        ->and($task->result_summary)->toBe('Repository environment set up successfully')
        ->and((float) $task->cost_usd)->toBe(3.00)
        ->and($task->num_turns)->toBe(20)
        ->and($task->duration_ms)->toBe(180000)
        ->and($task->completed_at)->not->toBeNull()
        ->and($repository->setup_status)->toBe('ready')
        ->and($repository->sandbox_snapshot)->not->toBeNull();
});

test('a ready setup stores the reported test command and keeps the old one when none is reported', function () {
    Process::fake(['*' => Process::result('')]);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);

    $repository = Repository::factory()->create([
        'slug' => 'cmd-repo',
        'path' => '/home/yak/repos/cmd-repo',
        'setup_status' => 'pending',
    ]);

    $runSetup = function (string $summary) use ($repository) {
        $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
            sessionId: 'sess_cmd',
            resultSummary: $summary,
            costUsd: 1.0,
            numTurns: 5,
            durationMs: 1000,
            isError: false,
            rawOutput: '{}',
        ));
        $this->app->instance(AgentRunner::class, $fake);
        $task = YakTask::factory()->pending()->create(['repo' => 'cmd-repo', 'mode' => TaskMode::Setup, 'source' => 'dashboard']);
        (new SetupYakJob($task))->handle($fake);

        return $repository->fresh()->test_command;
    };

    expect($runSetup("Done.\n```setup_result\n{\"status\": \"ready\", \"test_command\": \"php artisan test --compact\"}\n```"))
        ->toBe('php artisan test --compact')
        ->and($runSetup('Done, no block.'))->toBe('php artisan test --compact');
});

test('a finished setup dispatches the reviews held while it ran', function () {
    Queue::fake();
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_held', resultSummary: 'Done', costUsd: 1.0, numTurns: 1, durationMs: 1000, isError: false, rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Process::fake(['*' => Process::result('')]);

    Repository::factory()->pendingSetup()->create(['slug' => 'held-repo']);
    $review = YakTask::factory()->pending()->create(['repo' => 'held-repo', 'mode' => TaskMode::Review]);
    $setup = YakTask::factory()->pending()->create(['repo' => 'held-repo', 'mode' => TaskMode::Setup, 'source' => 'dashboard']);

    (new SetupYakJob($setup))->handle($fake);

    Queue::assertPushed(RunYakReviewJob::class, fn (RunYakReviewJob $job): bool => $job->task->is($review));
});

test('re-running setup destroys the existing template first so the clone starts from yak-base', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_resetup',
        resultSummary: 'Reconfigured',
        costUsd: 1.0,
        numTurns: 5,
        durationMs: 5000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'already-set-up',
        'sandbox_snapshot' => 'yak-tpl-already-set-up/ready',
        'sandbox_base_version' => null,
        'setup_status' => 'ready',
    ]);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'already-set-up',
        'mode' => TaskMode::Setup,
        'source' => 'dashboard',
    ]);

    (new SetupYakJob($task))->handle($fake);

    expect($fakeSandbox->invalidatedTemplates)->toContain('yak-tpl-already-set-up');
});

test('first-time setup skips invalidation (no existing template)', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_first',
        resultSummary: 'Set up',
        costUsd: 1.0,
        numTurns: 5,
        durationMs: 5000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->pendingSetup()->create(['slug' => 'fresh']);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'fresh',
        'mode' => TaskMode::Setup,
        'source' => 'dashboard',
    ]);

    (new SetupYakJob($task))->handle($fake);

    expect($fakeSandbox->invalidatedTemplates)->toBeEmpty();
    expect($fakeSandbox->destroyedTemplates)->toBe(['yak-tpl-fresh']);
});

test('setup promotes sandbox to repo template on success', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_1',
        resultSummary: 'Done',
        costUsd: 0.0,
        numTurns: 1,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'tpl-repo',
        'path' => '/home/yak/repos/tpl-repo',
        'setup_status' => 'pending',
    ]);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'tpl-repo',
        'mode' => TaskMode::Setup,
    ]);

    $job = new SetupYakJob($task);
    $job->handle($fake);

    expect($fakeSandbox->promotedTemplates)->toHaveCount(1)
        ->and($fakeSandbox->promotedTemplates[0])->toContain('tpl-repo');
});

test('setup transitions repo setup_status through running to ready on success', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_1',
        resultSummary: 'Done',
        costUsd: 0.0,
        numTurns: 1,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'run-repo',
        'path' => '/home/yak/repos/run-repo',
        'setup_status' => 'pending',
    ]);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'run-repo',
        'mode' => TaskMode::Setup,
    ]);

    $capturedStatuses = [];
    Repository::updating(function ($model) use (&$capturedStatuses) {
        if ($model->isDirty('setup_status')) {
            $capturedStatuses[] = $model->setup_status;
        }
    });

    $job = new SetupYakJob($task);
    $job->handle($fake);

    expect($capturedStatuses)->toContain('running')
        ->toContain('ready');
});

test('setup increments attempts', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_1',
        resultSummary: 'Done',
        costUsd: 0.0,
        numTurns: 1,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'att-repo',
        'path' => '/home/yak/repos/att-repo',
    ]);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'att-repo',
        'mode' => TaskMode::Setup,
        'attempts' => 0,
    ]);

    $job = new SetupYakJob($task);
    $job->handle($fake);

    $task->refresh();
    expect($task->attempts)->toBe(1);
});

test('agent budget is job timeout minus elapsed pre-agent time minus shutdown buffer', function () {
    // A fixed "$timeout - 30" ignores time spent on sandbox create + clone
    // before the agent starts, so the agent's graceful deadline lands at the
    // same instant as the worker's pcntl hard kill — and the hard kill wins,
    // discarding an otherwise-complete setup.
    $this->travelTo(now());

    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_budget',
        resultSummary: 'Done',
        costUsd: 0.0,
        numTurns: 1,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    // Sandbox creation burns 600s of the job budget before the agent starts.
    $fakeSandbox = new class extends FakeSandboxManager
    {
        public function create(YakTask $task, Repository $repository, ?bool $isLimited = null, string $server = SandboxReference::LOCAL): string
        {
            Carbon::setTestNow(now()->addSeconds(600));

            return parent::create($task, $repository, $isLimited, $server);
        }
    };
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    Repository::factory()->create(['slug' => 'slow-repo', 'path' => '/home/yak/repos/slow-repo']);
    $task = YakTask::factory()->pending()->create(['repo' => 'slow-repo', 'mode' => TaskMode::Setup]);

    (new SetupYakJob($task))->handle($fake);

    // 7200 (job timeout) - 600 (elapsed) - 180 (shutdown buffer)
    expect($fake->lastCall()->timeoutSeconds)->toBe(6420);
});

/*
|--------------------------------------------------------------------------
| Sandbox Lifecycle
|--------------------------------------------------------------------------
*/

test('sandbox is created and destroyed on setup', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_1',
        resultSummary: 'Done',
        costUsd: 0.0,
        numTurns: 1,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    Repository::factory()->create(['slug' => 'sb-repo', 'path' => '/home/yak/repos/sb-repo']);
    $task = YakTask::factory()->pending()->create(['repo' => 'sb-repo', 'mode' => TaskMode::Setup]);

    (new SetupYakJob($task))->handle($fake);

    expect($fakeSandbox->createdContainers)->toHaveCount(1)
        ->and($fakeSandbox->destroyedContainers)->toHaveCount(1);
});

test('sandbox is destroyed even when setup fails', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_err',
        resultSummary: 'Docker compose failed to start',
        costUsd: 0.25,
        numTurns: 1,
        durationMs: 5000,
        isError: true,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    Repository::factory()->create(['slug' => 'err-repo', 'path' => '/home/yak/repos/err-repo', 'setup_status' => 'pending']);
    $task = YakTask::factory()->pending()->create(['repo' => 'err-repo', 'mode' => TaskMode::Setup]);

    (new SetupYakJob($task))->handle($fake);

    expect($fakeSandbox->destroyedContainers)->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| Error Handling
|--------------------------------------------------------------------------
*/

test('claude error marks task failed and repo setup_status failed', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_err',
        resultSummary: 'Docker compose failed to start',
        costUsd: 0.25,
        numTurns: 1,
        durationMs: 5000,
        isError: true,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);

    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'err-repo',
        'path' => '/home/yak/repos/err-repo',
        'setup_status' => 'pending',
    ]);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'err-repo',
        'mode' => TaskMode::Setup,
    ]);

    $job = new SetupYakJob($task);
    $job->handle($fake);

    $task->refresh();
    $repository->refresh();

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toBe('Docker compose failed to start')
        ->and($task->completed_at)->not->toBeNull()
        ->and($repository->setup_status)->toBe('failed');
});

test('a setup that reports failure in its setup_result block fails with the reason', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_blocked',
        resultSummary: "I could not finish the setup.\n\n```setup_result\n{\"status\": \"failed\", \"reason\": \"npm ci cannot read @acme/uploader without NODE_AUTH_TOKEN.\"}\n```",
        costUsd: 0.4,
        numTurns: 9,
        durationMs: 90000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);
    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create(['slug' => 'blocked-repo', 'path' => '/home/yak/repos/blocked-repo', 'setup_status' => 'pending']);
    $task = YakTask::factory()->pending()->create(['repo' => 'blocked-repo', 'mode' => TaskMode::Setup]);

    (new SetupYakJob($task))->handle($fake);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toBe('Setup could not finish: npm ci cannot read @acme/uploader without NODE_AUTH_TOKEN.')
        ->and($repository->refresh()->setup_status)->toBe('failed');
});

/*
|--------------------------------------------------------------------------
| Queue Configuration
|--------------------------------------------------------------------------
*/

test('SetupYakJob dispatches to the yak-one-shots queue', function () {
    $task = YakTask::factory()->pending()->make();
    $job = new SetupYakJob($task);

    expect($job->queue)->toBe('yak-one-shots');
});

/*
|--------------------------------------------------------------------------
| Middleware
|--------------------------------------------------------------------------
*/

test('SetupYakJob has PausesDuringDrain, LimitsConcurrentSetups and ClaimsTaskAtomically middleware', function () {
    Process::fake();

    $repository = Repository::factory()->create(['slug' => 'mw-repo', 'path' => '/home/yak/repos/mw-repo']);
    $task = YakTask::factory()->pending()->create(['repo' => 'mw-repo']);

    $job = new SetupYakJob($task);
    $middleware = $job->middleware();

    expect($middleware)->toHaveCount(3)
        ->and($middleware[0])->toBeInstanceOf(PausesDuringDrain::class)
        ->and($middleware[1])->toBeInstanceOf(LimitsConcurrentSetups::class)
        ->and($middleware[2])->toBeInstanceOf(ClaimsTaskAtomically::class);
});

/*
|--------------------------------------------------------------------------
| Hard-kill retry guard
|--------------------------------------------------------------------------
*/

test('a hard-killed retry fails outright once the agent already ran for this task', function () {
    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create(['slug' => 'hardkill-repo', 'path' => '/home/yak/repos/hardkill-repo']);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'hardkill-repo',
        'mode' => TaskMode::Setup,
        'source' => 'dashboard',
    ]);

    $job = new SetupYakJob($task);

    // Simulate a previous attempt that reached the agent before a worker
    // timeout/SIGKILL/OOM hard-killed it without ever calling failed().
    $this->travel(1)->minutes();
    TaskLogger::info($task, 'Starting Claude agent');

    $fake = new FakeAgentRunner;
    $this->app->instance(AgentRunner::class, $fake);
    $fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $fakeSandbox);

    $job->job = new class
    {
        public function attempts(): int
        {
            return 2;
        }
    };

    $job->handle($fake);

    $task->refresh();
    $repository->refresh();

    expect($task->status)->toBe(TaskStatus::Failed);
    expect($repository->setup_status)->toBe('failed');
    expect($fake->calls)->toBeEmpty();
    expect($fakeSandbox->createdContainers)->toBeEmpty();
});

test('a first attempt runs normally even though tries is 1', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_first',
        resultSummary: 'ok',
        costUsd: 1.0,
        numTurns: 5,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create(['slug' => 'first-attempt-repo', 'path' => '/home/yak/repos/first-attempt-repo']);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'first-attempt-repo',
        'mode' => TaskMode::Setup,
        'source' => 'dashboard',
    ]);

    $job = new SetupYakJob($task);
    $job->handle($fake);

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Success);
    expect($fake->calls)->toHaveCount(1);
});

test('a retry with no prior agent run proceeds normally (e.g. release from a middleware hold)', function () {
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_retry',
        resultSummary: 'ok',
        costUsd: 1.0,
        numTurns: 5,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);

    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create(['slug' => 'held-retry-repo', 'path' => '/home/yak/repos/held-retry-repo']);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'held-retry-repo',
        'mode' => TaskMode::Setup,
        'source' => 'dashboard',
    ]);

    $job = new SetupYakJob($task);
    $job->job = new class
    {
        public function attempts(): int
        {
            return 2;
        }
    };

    $job->handle($fake);

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Success);
    expect($fake->calls)->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| Dashboard dispatch
|--------------------------------------------------------------------------
*/

test('creating a repo dispatches SetupYakJob', function () {
    Queue::fake();

    $this->actingAs($admin = User::factory()->create(['is_admin' => true]));
    offerRepositories($admin, 'acme/new-repo');

    $this->post(route('repos.store'), [
        'name' => 'New Repo',
        'selected_github_repo' => 'acme/new-repo',
        'git_url' => 'https://github.com/acme/new-repo.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertRedirect();

    Queue::assertPushed(SetupYakJob::class, function ($job) {
        return $job->task->mode === TaskMode::Setup
            && $job->task->repo === 'acme/new-repo';
    });
});

test('rerun setup dispatches SetupYakJob', function () {
    Queue::fake();

    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $repository = Repository::factory()->create([
        'slug' => 'rerun-repo',
        'path' => '/home/yak/repos/rerun-repo',
        'setup_status' => 'failed',
    ]);

    $this->post(route('repos.rerun-setup', $repository))->assertRedirect();

    Queue::assertPushed(SetupYakJob::class, function ($job) {
        return $job->task->repo === 'rerun-repo';
    });
});

test('a setup task records the dashboard user who started it', function () {
    Queue::fake();
    $user = User::factory()->create(['is_admin' => true]);
    $this->actingAs($user);
    $repository = Repository::factory()->create(['slug' => 'starter-repo', 'setup_status' => 'failed']);

    $this->post(route('repos.rerun-setup', $repository))->assertRedirect();

    Queue::assertPushed(SetupYakJob::class, fn ($job): bool => $job->task->started_by_user_id === $user->id
        && $job->task->responsible_user_id === $user->id);
});

test('a repository created from the dashboard records who started its setup', function () {
    Queue::fake();
    $user = User::factory()->create(['is_admin' => true]);
    $this->actingAs($user);
    offerRepositories($user, 'acme/owned-repo');

    $this->post(route('repos.store'), [
        'name' => 'Owned Repo',
        'selected_github_repo' => 'acme/owned-repo',
        'git_url' => 'https://github.com/acme/owned-repo.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertRedirect();

    Queue::assertPushed(SetupYakJob::class, fn ($job): bool => $job->task->started_by_user_id === $user->id);
});

/*
|--------------------------------------------------------------------------
| Artisan Command
|--------------------------------------------------------------------------
*/

test('yak:setup-repo command dispatches SetupYakJob', function () {
    Queue::fake();

    $repository = Repository::factory()->create([
        'slug' => 'cmd-repo',
        'name' => 'Command Repo',
        'path' => '/home/yak/repos/cmd-repo',
    ]);

    $this->artisan('yak:setup-repo', ['slug' => 'cmd-repo'])
        ->assertSuccessful();

    Queue::assertPushed(SetupYakJob::class, function ($job) {
        return $job->task->repo === 'cmd-repo'
            && $job->task->mode === TaskMode::Setup;
    });

    $repository->refresh();
    expect($repository->setup_status)->toBe('pending')
        ->and($repository->setup_task_id)->not->toBeNull();
});

test('yak:setup-repo command fails for unknown repo', function () {
    $this->artisan('yak:setup-repo', ['slug' => 'nonexistent-repo'])
        ->assertFailed();
});

/*
|--------------------------------------------------------------------------
| Prompt Template
|--------------------------------------------------------------------------
*/

test('setup prompt template includes repo name and setup steps', function () {
    $prompt = YakPromptBuilder::setupPrompt('My Project');

    expect($prompt)
        ->toContain('My Project')
        ->toContain('docker-compose up -d')
        ->toContain('Install dependencies')
        ->toContain('Run database migrations')
        ->toContain('Do NOT make any code changes');
});

test('setup prompt shows an existing preview manifest verbatim so a re-run keeps hand-tuned steps', function () {
    $refresh = "cd /workspace && sed -i 's|^APP_ENV=.*|APP_ENV=preview|' .env && npm run build";

    $prompt = YakPromptBuilder::setupPrompt('My Project', ['port' => 8090, 'checkout_refresh' => $refresh]);

    expect($prompt)
        ->toContain('This repository already has a preview manifest')
        ->toContain(json_encode($refresh, JSON_UNESCAPED_SLASHES))
        ->toContain('"port": 8090');
});

test('setup prompt has no existing-manifest section on a first run', function () {
    expect(YakPromptBuilder::setupPrompt('My Project'))
        ->not->toContain('This repository already has a preview manifest');
});

test('setup job hands the agent the repository\'s current preview manifest', function () {
    fakeYakFiles([]);

    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_setup_rerun',
        resultSummary: 'Docker compose failed to start',
        costUsd: 0.25,
        numTurns: 1,
        durationMs: 5000,
        isError: true,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Process::fake(['*' => Process::result('')]);

    Repository::factory()->create([
        'slug' => 'rerun-repo',
        'path' => '/home/yak/repos/rerun-repo',
        'setup_status' => 'pending',
        'preview_manifest' => ['port' => 8090, 'checkout_refresh' => 'hand-tuned-refresh-step'],
    ]);
    $task = YakTask::factory()->pending()->create(['repo' => 'rerun-repo', 'mode' => TaskMode::Setup, 'source' => 'dashboard']);

    (new SetupYakJob($task))->handle($fake);

    expect($fake->lastCall()->prompt)->toContain('hand-tuned-refresh-step');
});

test('taskPrompt routes setup mode to setup template', function () {
    $task = YakTask::factory()->pending()->make([
        'mode' => TaskMode::Setup,
        'repo' => 'test-repo',
    ]);

    $prompt = YakPromptBuilder::taskPrompt($task, ['repo_name' => 'Test Repo']);

    expect($prompt)
        ->toContain('Test Repo')
        ->toContain('Set up the development environment');
});

test('a finished setup sends a result notice', function () {
    Queue::fake([SendNotificationJob::class]);
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_setup_notice',
        resultSummary: 'Ready',
        costUsd: 1.00,
        numTurns: 2,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Process::fake(['*' => Process::result('')]);

    Repository::factory()->create(['slug' => 'notice-repo', 'name' => 'Notice Repo', 'path' => '/home/yak/repos/notice-repo', 'setup_status' => 'pending']);
    $task = YakTask::factory()->pending()->create(['repo' => 'notice-repo', 'mode' => TaskMode::Setup, 'source' => 'dashboard']);

    (new SetupYakJob($task))->handle($fake);

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $notification): bool => $notification->type === NotificationType::Result
        && str_contains($notification->message, 'Notice Repo'));
});

test('a failed setup sends one error notice', function () {
    Queue::fake([SendNotificationJob::class]);
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_setup_fail',
        resultSummary: 'Docker compose failed to start',
        costUsd: 0.25,
        numTurns: 1,
        durationMs: 5000,
        isError: true,
        rawOutput: '{}',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Process::fake(['*' => Process::result('')]);

    Repository::factory()->create(['slug' => 'fail-repo', 'path' => '/home/yak/repos/fail-repo', 'setup_status' => 'pending']);
    $task = YakTask::factory()->pending()->create(['repo' => 'fail-repo', 'mode' => TaskMode::Setup, 'source' => 'dashboard']);

    (new SetupYakJob($task))->handle($fake);

    expect(Queue::pushed(SendNotificationJob::class, fn (SendNotificationJob $notification): bool => $notification->type === NotificationType::Error))
        ->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| Setup config pull request
|--------------------------------------------------------------------------
*/

function runSetupEmittingManifest(string $healthProbePath = '/'): array
{
    $summary = "Done.\n\n```preview_manifest\n" . json_encode([
        'port' => 3000, 'health_probe_path' => $healthProbePath, 'cold_start' => 'npm start', 'checkout_refresh' => 'npm install',
    ]) . "\n```";
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_cfg', resultSummary: $summary, costUsd: 1.0, numTurns: 5, durationMs: 1000, isError: false, rawOutput: '{}',
    ));
    app()->instance(AgentRunner::class, $fake);
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'cfg-repo', 'name' => 'Cfg Repo', 'github_full_name' => 'acme/api', 'default_branch' => 'main',
        'setup_status' => 'pending', 'ci_system' => 'github_actions',
    ]);
    $task = YakTask::factory()->pending()->create(['repo' => 'cfg-repo', 'mode' => TaskMode::Setup, 'source' => 'dashboard']);

    (new SetupYakJob($task))->handle($fake);

    return [$repository->fresh(), $task->fresh()];
}

test('setup opens a PR adding .yak/ files when the repository has none', function () {
    fakeYakFiles([]);
    fakeGithubConfigPullRequestApi();

    [$repository, $task] = runSetupEmittingManifest();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($repository->preview_manifest['port'])->toBe(3000);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls')
        && $request['head'] === 'yak/setup-config'
        && $request['title'] === 'Add Yak config for Cfg Repo'
        && str_contains($request['body'], "Yak's setup task prepared the sandbox for this repository")
        && str_contains($request['body'], 'Yak already uses these values. Merging makes them reviewable here.'));
});

test('the setup PR carries the CI system as it is when the PR opens, not as it was when the job loaded the repository', function () {
    fakeYakFiles([]);
    fakeGithubConfigPullRequestApi();
    Repository::updated(function (Repository $repository): void {
        if ($repository->wasChanged('setup_status') && $repository->setup_status === 'ready') {
            DB::table('repositories')->where('id', $repository->id)->update(['ci_system' => 'drone']);
        }
    });

    runSetupEmittingManifest();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs') && str_contains((string) base64_decode((string) $request['content'], true) . (string) $request['content'], 'ci: drone'));
});

test('setup opens the config PR only after the repository is ready', function () {
    $snapshotWhenPullRequestOpened = 'not opened';
    Http::fake(function (Request $request) use (&$snapshotWhenPullRequestOpened) {
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/pulls')) {
            $snapshotWhenPullRequestOpened = Repository::where('slug', 'cfg-repo')->value('sandbox_snapshot');
        }

        return null;
    });
    fakeYakFiles([]);
    fakeGithubConfigPullRequestApi();

    runSetupEmittingManifest();

    expect($snapshotWhenPullRequestOpened)->not->toBeEmpty()->not->toBe('not opened');
});

test('setup opens no PR when .yak/ files already exist', function () {
    fakeYakFiles(['config.yml' => "version: 1\n"]);
    fakeGithubConfigPullRequestApi();

    [$repository, $task] = runSetupEmittingManifest();

    expect($task->status)->toBe(TaskStatus::Success)->and($repository->preview_manifest)->not->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls'));
});

test('setup opens no PR when .yak/ could not be read', function () {
    fakeGithubConfigPullRequestApi();

    [, $task] = runSetupEmittingManifest();

    expect($task->status)->toBe(TaskStatus::Success);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls'));
});

test('setup still succeeds and logs a warning when the PR cannot be opened', function () {
    fakeYakFiles([]);
    fakeGithubConfigPullRequestApi(500);

    [$repository, $task] = runSetupEmittingManifest();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($repository->preview_manifest['port'])->toBe(3000)
        ->and($task->logs()->where('level', 'warning')->where('message', 'like', 'Could not open the .yak/ setup PR%')->exists())->toBeTrue();
});

test('a hostile health probe path stays in one table cell of the setup PR', function () {
    fakeYakFiles([]);
    fakeGithubConfigPullRequestApi();

    runSetupEmittingManifest("/a`b|c\nd");

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls')
        && str_contains($request['body'], "| `.yak/preview.yml` | Port 3000, health probe `/a'b\\|c d`, start and refresh commands |"));
});

/*
|--------------------------------------------------------------------------
| Template build runs .yak/setup.sh
|--------------------------------------------------------------------------
*/

function runSetupWithScript(?FakeSandboxManager $sandbox = null, array $repositoryAttributes = []): array
{
    $fake = (new FakeAgentRunner)->queueResult(new AgentRunResult(
        sessionId: 'sess_script',
        resultSummary: 'Done',
        costUsd: 0.0,
        numTurns: 1,
        durationMs: 1000,
        isError: false,
        rawOutput: '{}',
    ));
    app()->instance(AgentRunner::class, $fake);

    $sandbox ??= new class extends FakeSandboxManager
    {
        public function promoteToTemplate(string $containerName, Repository $repository): string
        {
            $this->commands[] = 'PROMOTE';

            return parent::promoteToTemplate($containerName, $repository);
        }
    };
    app()->instance(IncusSandboxManager::class, $sandbox);
    Process::fake(['*' => Process::result('')]);

    $repository = Repository::factory()->create([
        'slug' => 'script-repo',
        'path' => '/home/yak/repos/script-repo',
        'setup_status' => 'pending',
        ...$repositoryAttributes,
    ]);
    $task = YakTask::factory()->pending()->create(['repo' => 'script-repo', 'mode' => TaskMode::Setup]);

    (new SetupYakJob($task))->handle($fake);

    return [$repository->refresh(), $task->refresh(), $sandbox];
}

test('the template build runs .yak/setup.sh before promoting when the script exists', function () {
    [, , $sandbox] = runSetupWithScript();

    $commands = $sandbox->commands;
    $scriptAt = array_search(true, array_map(fn ($c) => str_contains($c, 'bash .yak/setup.sh'), $commands), true);
    $promoteAt = array_search('PROMOTE', $commands, true);

    expect($scriptAt)->not->toBeFalse()
        ->and($promoteAt)->toBeGreaterThan($scriptAt);
});

test('build credentials are in the exec environment only', function () {
    [, , $sandbox] = runSetupWithScript(repositoryAttributes: ['build_credentials' => ['NPM_TOKEN' => 'tok-secret-1']]);

    $command = collect($sandbox->commands)->first(fn ($c) => str_contains($c, 'bash .yak/setup.sh'));

    expect($command)->not->toContain('tok-secret-1')
        ->and($sandbox->environments[$command])->toBe(['NPM_TOKEN' => 'tok-secret-1']);
});

test('a failing setup.sh fails the setup and does not promote', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('bash .yak/setup.sh', 'npm ERR with tok-secret-1 and https://user:pw@host/x');

    [$repository, $task, $sandbox] = runSetupWithScript($sandbox, ['build_credentials' => ['NPM_TOKEN' => 'tok-secret-1']]);

    expect($repository->setup_status)->toBe('failed')
        ->and($repository->sandbox_snapshot)->toBeNull()
        ->and($sandbox->promotedTemplates)->toBe([])
        ->and($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('.yak/setup.sh failed (exit 1)')
        ->and($task->error_log)->not->toContain('tok-secret-1')
        ->and($task->error_log)->not->toContain('user:pw');
});

test('without a script nothing runs and the template is promoted as before', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('[ -f', '', 1);

    [$repository, , $sandbox] = runSetupWithScript($sandbox);

    expect($sandbox->commandsMatching('bash .yak/setup.sh'))->toBe([])
        ->and($sandbox->promotedTemplates)->toHaveCount(1)
        ->and($repository->setup_status)->toBe('ready');
});

test('the stored hash is the hash of the script that ran', function () {
    $sandbox = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            return str_starts_with($command, 'cat ') && str_contains($command, 'setup.sh')
                ? Process::result("echo built\n")
                : parent::run($containerName, $command, $timeout, $asRoot, $input, $output, $env);
        }
    };

    [$repository] = runSetupWithScript($sandbox);

    expect($repository->setup_script_hash)->toBe(SetupScriptHash::forContents("echo built\n"));
});

test('the stored preview fingerprint is the hash of the preview config the template was built from', function () {
    $sandbox = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            return str_starts_with($command, 'cat ') && str_contains($command, 'preview.yml')
                ? Process::result("port: 80\n")
                : parent::run($containerName, $command, $timeout, $asRoot, $input, $output, $env);
        }
    };

    [$repository] = runSetupWithScript($sandbox);

    expect($repository->preview_manifest_hash)->toBe(SetupScriptHash::forContents("port: 80\n"));
});

test('rerun setup reuses a setup that is still running instead of starting a second one', function () {
    Queue::fake();
    $this->actingAs($admin = User::factory()->create(['is_admin' => true]));
    offerRepositories($admin, 'acme/busy-repo');

    $this->post(route('repos.store'), [
        'name' => 'Busy Repo',
        'selected_github_repo' => 'acme/busy-repo',
        'git_url' => 'https://github.com/acme/busy-repo.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertRedirect();

    $repository = Repository::where('slug', 'acme/busy-repo')->firstOrFail();
    $running = $repository->setupTask;

    $this->post(route('repos.rerun-setup', $repository))
        ->assertRedirect(route('repos.runs.show', [$repository, $running]))
        ->assertSessionHas('success', 'Setup is already running.');

    expect(YakTask::where('repo', 'acme/busy-repo')->where('mode', TaskMode::Setup)->count())->toBe(1);
    Queue::assertPushed(SetupYakJob::class, 1);
});

test('rerun setup starts a new setup once the last one finished', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $finished = YakTask::factory()->create(['repo' => 'done-repo', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Failed]);
    $repository = Repository::factory()->create(['slug' => 'done-repo', 'setup_status' => 'failed', 'setup_task_id' => $finished->id]);

    $this->post(route('repos.rerun-setup', $repository))->assertRedirect();

    expect($repository->fresh()->setup_task_id)->not->toBe($finished->id);
});

test('setup prompt shows what earlier setups did as a head start', function () {
    $prompt = YakPromptBuilder::setupPrompt('My Project', null, [
        'report' => 'Installed php8.5-intl with apt',
        'steps' => ['docker compose up -d'],
        'failures' => ['.yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN'],
    ]);

    expect($prompt)
        ->toContain('What earlier setups of this repository did')
        ->toContain('Installed php8.5-intl with apt')
        ->toContain("```bash\ndocker compose up -d\n")
        ->toContain('- .yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN');
    expect(YakPromptBuilder::setupPrompt('My Project'))->not->toContain('What earlier setups of this repository did');
});

test('a setup stopped by the usage limit keeps the stop with its reset time', function () {
    $fake = (new FakeAgentRunner)->queueResult(AgentRunResult::classifiedFailure(
        TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-17 13:00:00', 'UTC')),
        'usage_limit',
    ));
    $this->app->instance(AgentRunner::class, $fake);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Process::fake(['*' => Process::result('')]);
    Repository::factory()->create(['slug' => 'test-repo', 'setup_status' => 'pending']);
    $task = YakTask::factory()->pending()->create(['repo' => 'test-repo', 'mode' => TaskMode::Setup, 'source' => 'system']);

    (new SetupYakJob($task))->handle($fake);

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and(TaskStop::usageLimitResetTime($task->fresh()->stop_summary))->toBe('13:00')
        ->and($task->fresh()->error_log)->toBe('The Claude account has reached its usage limit')
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'Task failed')->value('level'))->toBe('info');
});

test('a setup without a free place waits and leaves the old template alone', function () {
    config()->set('yak.sandbox.one_shot_places', 1);
    $sandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $sandbox);
    YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);
    $repository = Repository::factory()->create(['slug' => 'full-repo', 'sandbox_snapshot' => 'yak-tpl-full-repo/ready', 'setup_status' => 'pending']);
    $task = YakTask::factory()->pending()->create(['repo' => 'full-repo', 'mode' => TaskMode::Setup]);
    $job = (new SetupYakJob($task))->withFakeQueueInteractions();

    $job->handle(new FakeAgentRunner);

    expect($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->fresh()->sandbox_host)->toBeNull()
        ->and($sandbox->invalidatedTemplates)->toBe([])
        ->and($sandbox->createdContainers)->toBe([])
        ->and($task->fresh()->attempts)->toBe(0)
        ->and($repository->fresh()->setup_status)->toBe('pending')
        ->and(TaskRun::where('yak_task_id', $task->id)->count())->toBe(0)
        ->and(TaskLog::where('yak_task_id', $task->id)->count())->toBe(0);
    $job->assertReleased(30);
});

test('a retried setup that waited for a place runs, also when an earlier run reached the agent', function () {
    config()->set('yak.sandbox.one_shot_places', 1);
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $review = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);
    Repository::factory()->create(['slug' => 'retried-repo']);
    $task = YakTask::factory()->pending()->create(['repo' => 'retried-repo', 'mode' => TaskMode::Setup]);
    TaskLogger::info($task, 'Starting Claude agent');
    $this->travel(5)->minutes();
    $agent = (new FakeAgentRunner)->queueException(new AccountSlotUnavailable('busy'));
    $job = new SetupYakJob($task);

    foreach ([1, 2] as $attempt) {
        $try = unserialize(serialize($job))->withFakeQueueInteractions();
        $try->job->attempts = $attempt;
        $try->handle($agent);
        expect($task->fresh()->status)->toBe(TaskStatus::Pending)
            ->and($agent->calls)->toHaveCount($attempt - 1);
        $review->update(['status' => TaskStatus::Success]);
    }
});

test('a setup that waits for the Claude account gives its place back after its sandbox is gone', function () {
    $sandbox = new class extends FakeSandboxManager
    {
        public ?string $hostWhenDestroyed = null;

        public function destroy(string $containerName): void
        {
            $this->hostWhenDestroyed = YakTask::query()->where('repo', 'busy-repo')->value('sandbox_host');
            parent::destroy($containerName);
        }
    };
    $this->app->instance(IncusSandboxManager::class, $sandbox);
    Repository::factory()->create(['slug' => 'busy-repo']);
    $task = YakTask::factory()->pending()->create(['repo' => 'busy-repo', 'mode' => TaskMode::Setup]);
    $job = (new SetupYakJob($task))->withFakeQueueInteractions();

    $job->handle((new FakeAgentRunner)->queueException(new AccountSlotUnavailable('busy')));

    expect($sandbox->hostWhenDestroyed)->toBe('local')
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->fresh()->sandbox_host)->toBeNull();
    $job->assertReleased(30);
});

test('a setup goes back to the queue when the choice of its place fails', function () {
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $this->mock(SandboxPlacement::class)->shouldReceive('placeSetup')->andThrow(new RuntimeException('Redis went away'));
    Repository::factory()->create(['slug' => 'unlucky-repo']);
    $task = YakTask::factory()->pending()->create(['repo' => 'unlucky-repo', 'mode' => TaskMode::Setup]);
    $job = (new SetupYakJob($task))->withFakeQueueInteractions();

    $job->handle(new FakeAgentRunner);

    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    $job->assertReleased(30);
});
