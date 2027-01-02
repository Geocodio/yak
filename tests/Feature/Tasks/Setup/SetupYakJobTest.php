<?php

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\TaskLogger;
use App\Services\Threads\SetupScriptHash;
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

function tasksG4AgentResult(string $summary = 'Done', bool $isError = false): AgentRunResult
{
    return new AgentRunResult(sessionId: 'sess_setup', resultSummary: $summary, costUsd: 3.00, numTurns: 20, durationMs: 180000, isError: $isError, rawOutput: '{}');
}

/** A sandbox that records the promotion among its commands, spends ten minutes on creation and holds the setup files. */
function tasksG4SetupSandbox(): FakeSandboxManager
{
    return new class extends FakeSandboxManager
    {
        public ?string $hostWhenDestroyed = null;

        public function create(YakTask $task, Repository $repository, ?bool $isLimited = null, string $server = SandboxReference::LOCAL, ?string $source = null): string
        {
            Carbon::setTestNow(now()->addSeconds(600));
            CarbonImmutable::setTestNow(Carbon::now());

            return parent::create($task, $repository, $isLimited, $server);
        }

        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            if (str_starts_with($command, 'cat ')) {
                return Process::result(str_contains($command, 'setup.sh') ? "echo built\n" : "port: 80\n");
            }

            return parent::run($containerName, $command, $timeout, $asRoot, $input, $output, $env);
        }

        public function promoteToTemplate(string $containerName, Repository $repository): string
        {
            $this->commands[] = 'PROMOTE';

            return parent::promoteToTemplate($containerName, $repository);
        }

        public function destroy(string $containerName): void
        {
            $this->hostWhenDestroyed = YakTask::query()->where('mode', TaskMode::Setup)->value('sandbox_host');
            parent::destroy($containerName);
        }
    };
}

/**
 * @param  array<string, mixed>  $repository
 * @return array{0: YakTask, 1: Repository}
 */
function tasksG4SetupTask(array $repository = []): array
{
    $repository = Repository::factory()->create(['slug' => 'acme-app', 'name' => 'Acme App', 'setup_status' => 'pending', 'sandbox_snapshot' => null, ...$repository]);
    $task = YakTask::factory()->pending()->create(['repo' => $repository->slug, 'mode' => TaskMode::Setup, 'source' => 'dashboard']);

    return [$task, $repository];
}

/** Runs the whole setup job with one agent answer. */
function tasksG4RunSetup(YakTask $task, AgentRunResult $result, ?FakeSandboxManager $sandbox = null): FakeAgentRunner
{
    $agent = (new FakeAgentRunner)->queueResult($result);
    app()->instance(AgentRunner::class, $agent);
    app()->instance(IncusSandboxManager::class, $sandbox ?? new FakeSandboxManager);
    (new SetupYakJob($task))->handle($agent);

    return $agent;
}

beforeEach(function () {
    Queue::fake();
    Process::fake(['*' => Process::result('')]);
});

test('a successful setup builds the template, marks the repository ready and reports it', function () {
    [$task, $repository] = tasksG4SetupTask(['build_credentials' => ['NPM_TOKEN' => 'tok-secret-1'], 'preview_manifest' => ['port' => 8090, 'checkout_refresh' => 'hand-tuned-refresh-step']]);
    $review = YakTask::factory()->pending()->create(['repo' => $repository->slug, 'mode' => TaskMode::Review]);
    $statuses = [];
    Repository::updating(function (Repository $model) use (&$statuses): void {
        if ($model->isDirty('setup_status')) {
            $statuses[] = $model->setup_status;
        }
    });
    $sandbox = tasksG4SetupSandbox();

    $agent = tasksG4RunSetup($task, tasksG4AgentResult("Ready.\n```setup_result\n{\"status\": \"ready\", \"test_command\": \"php artisan test --compact\"}\n```"), $sandbox);

    $task->refresh();
    $repository->refresh();
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->session_id)->toBe('sess_setup')
        ->and($task->result_summary)->toStartWith('Ready.')
        ->and((float) $task->cost_usd)->toBe(3.00)
        ->and($task->num_turns)->toBe(20)
        ->and($task->duration_ms)->toBe(180000)
        ->and($task->attempts)->toBe(1)
        ->and($task->completed_at)->not->toBeNull()
        ->and($statuses)->toBe(['running', 'ready'])
        ->and($repository->sandbox_snapshot)->not->toBeNull()
        ->and($repository->test_command)->toBe('php artisan test --compact')
        ->and($repository->setup_script_hash)->toBe(SetupScriptHash::forContents("echo built\n"))
        ->and($repository->preview_manifest_hash)->toBe(SetupScriptHash::forContents("port: 80\n"))
        ->and($sandbox->destroyedTemplates)->toBe(['yak-tpl-acme-app'])
        ->and($sandbox->invalidatedTemplates)->toBe([])
        ->and($sandbox->createdContainers)->toHaveCount(1)
        ->and($sandbox->destroyedContainers)->toHaveCount(1)
        ->and($sandbox->promotedTemplates)->toHaveCount(1)
        ->and($sandbox->promotedTemplates[0])->toContain('acme-app')
        // 7200 seconds of the job, less 600 spent before the agent and 180 kept to shut down.
        ->and($agent->lastCall()->timeoutSeconds)->toBe(6420)
        ->and($agent->lastCall()->prompt)->toContain('hand-tuned-refresh-step');

    $script = collect($sandbox->commands)->search(fn (string $command): bool => str_contains($command, 'bash .yak/setup.sh'));
    $command = $sandbox->commands[$script];
    expect(array_search('PROMOTE', $sandbox->commands, true))->toBeGreaterThan($script)
        ->and($command)->not->toContain('tok-secret-1')
        ->and($sandbox->environments[$command])->toBe(['NPM_TOKEN' => 'tok-secret-1']);
    Queue::assertPushed(RunYakReviewJob::class, fn (RunYakReviewJob $job): bool => $job->task->is($review));
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Result && str_contains($job->message, 'Acme App'));
});

test('a repeated setup replaces the old template, keeps the test command and skips a missing script, also on a second attempt', function () {
    [$task, $repository] = tasksG4SetupTask(['sandbox_snapshot' => 'yak-tpl-acme-app/ready', 'setup_status' => 'ready', 'sandbox_base_version' => null, 'test_command' => 'vendor/bin/pest']);
    // An agent run from before this job was queued does not count against it.
    TaskLogger::info($task, 'Starting Claude agent');
    $this->travel(5)->minutes();
    $agent = (new FakeAgentRunner)->queueResult(tasksG4AgentResult('Done, no block.'));
    $sandbox = (new FakeSandboxManager)->failCommand('[ -f', '', 1);
    app()->instance(IncusSandboxManager::class, $sandbox);
    $job = (new SetupYakJob($task))->withFakeQueueInteractions();
    $job->job->attempts = 2;

    $job->handle($agent);

    expect($task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($agent->calls)->toHaveCount(1)
        ->and($sandbox->invalidatedTemplates)->toBe(['yak-tpl-acme-app'])
        ->and($sandbox->commandsMatching('bash .yak/setup.sh'))->toBe([])
        ->and($sandbox->promotedTemplates)->toHaveCount(1)
        ->and($repository->fresh()->setup_status)->toBe('ready')
        ->and($repository->fresh()->test_command)->toBe('vendor/bin/pest');
});

test('a failed agent run fails the task and the repository, removes the sandbox and sends one error notice', function (string $summary, bool $isError, string $error) {
    [$task, $repository] = tasksG4SetupTask();
    $sandbox = new FakeSandboxManager;

    tasksG4RunSetup($task, tasksG4AgentResult($summary, $isError), $sandbox);

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->error_log)->toBe($error)
        ->and($task->fresh()->completed_at)->not->toBeNull()
        ->and((float) $task->fresh()->cost_usd)->toBe(3.00)
        ->and($repository->fresh()->setup_status)->toBe('failed')
        ->and($sandbox->promotedTemplates)->toBe([])
        ->and($sandbox->destroyedContainers)->toHaveCount(1)
        ->and(Queue::pushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error))->toHaveCount(1);
})->with([
    'the agent errors' => ['Docker compose failed to start', true, 'Docker compose failed to start'],
    'the agent reports that setup could not finish' => [
        "I could not finish.\n\n```setup_result\n{\"status\": \"failed\", \"reason\": \"npm ci needs NODE_AUTH_TOKEN.\"}\n```", false,
        'Setup could not finish: npm ci needs NODE_AUTH_TOKEN.',
    ],
]);

test('a failing setup script fails the setup without credentials in the error and promotes nothing', function () {
    [$task, $repository] = tasksG4SetupTask(['build_credentials' => ['NPM_TOKEN' => 'tok-secret-1']]);
    $sandbox = (new FakeSandboxManager)->failCommand('bash .yak/setup.sh', 'npm ERR with tok-secret-1 and https://user:pw@host/x');

    tasksG4RunSetup($task, tasksG4AgentResult(), $sandbox);

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->error_log)->toContain('.yak/setup.sh failed (exit 1)')
        ->and($task->fresh()->error_log)->toContain('npm ERR')
        ->and($task->fresh()->error_log)->not->toContain('tok-secret-1')
        ->and($task->fresh()->error_log)->not->toContain('user:pw')
        ->and($repository->fresh()->setup_status)->toBe('failed')
        ->and($repository->fresh()->sandbox_snapshot)->toBeNull()
        ->and($sandbox->promotedTemplates)->toBe([]);
});

test('a setup stopped by the usage limit keeps the stop with its reset time', function () {
    [$task] = tasksG4SetupTask();

    tasksG4RunSetup($task, AgentRunResult::classifiedFailure(
        TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-17 13:00:00', 'UTC')),
        'usage_limit',
    ));

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and(TaskStop::usageLimitResetTime($task->fresh()->stop_summary))->toBe('13:00')
        ->and($task->fresh()->error_log)->toBe('The Claude account has reached its usage limit')
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'Task failed')->value('level'))->toBe('info');
});

test('a retry after the agent already started for this job fails without a second agent run', function () {
    [$task, $repository] = tasksG4SetupTask();
    $job = (new SetupYakJob($task))->withFakeQueueInteractions();
    $job->job->attempts = 2;
    $this->travel(1)->minutes();
    TaskLogger::info($task, 'Starting Claude agent');
    $sandbox = new FakeSandboxManager;
    app()->instance(IncusSandboxManager::class, $sandbox);

    $job->handle($agent = new FakeAgentRunner);

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($repository->fresh()->setup_status)->toBe('failed')
        ->and($agent->calls)->toBe([])
        ->and($sandbox->createdContainers)->toBe([]);
});

test('a setup waits for a free place and for the Claude account, holding its place until the sandbox is gone', function () {
    config()->set('yak.sandbox.one_shot_places', 1);
    $sandbox = tasksG4SetupSandbox();
    app()->instance(IncusSandboxManager::class, $sandbox);
    $review = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);
    [$task, $repository] = tasksG4SetupTask(['sandbox_snapshot' => 'yak-tpl-acme-app/ready']);
    $agent = (new FakeAgentRunner)->queueException(new AccountSlotUnavailable('busy'));
    $job = new SetupYakJob($task);

    $first = unserialize(serialize($job))->withFakeQueueInteractions();
    $first->handle($agent);

    $first->assertReleased(30);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->fresh()->sandbox_host)->toBeNull()
        ->and($task->fresh()->attempts)->toBe(0)
        ->and($sandbox->invalidatedTemplates)->toBe([])
        ->and($sandbox->createdContainers)->toBe([])
        ->and($repository->fresh()->setup_status)->toBe('pending')
        ->and(TaskRun::where('yak_task_id', $task->id)->count())->toBe(0)
        ->and(TaskLog::where('yak_task_id', $task->id)->count())->toBe(0);

    $review->update(['status' => TaskStatus::Success]);
    $second = unserialize(serialize($job))->withFakeQueueInteractions();
    $second->job->attempts = 2;
    $second->handle($agent);

    $second->assertReleased(30);
    expect($agent->calls)->toHaveCount(1)
        ->and($sandbox->hostWhenDestroyed)->toBe('local')
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->fresh()->sandbox_host)->toBeNull()
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'Starting Claude agent')->count())->toBe(0);
});

test('a setup goes back to the queue when the choice of its place fails', function () {
    $this->mock(SandboxPlacement::class)->shouldReceive('placeSetup')->andThrow(new RuntimeException('Redis went away'));
    [$task] = tasksG4SetupTask();
    $job = (new SetupYakJob($task))->withFakeQueueInteractions();

    $job->handle(new FakeAgentRunner);

    $job->assertReleased(30);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
});

/** GitHub for the `.yak/` pull request of acme/api. */
function tasksG4FakeConfigPullRequests(int $pullRequestStatus = 201): void
{
    fakeGithubConfigPullRequestApi($pullRequestStatus, [
        'api.github.com/repos/*/installation' => Http::response(['id' => 99999]),
        'api.github.com/repos/acme/api/compare/*' => Http::response([], 404),
        'api.github.com/repos/acme-app' => Http::response([], 404),
    ]);
}

/** A setup that reports a preview manifest, so it may open the `.yak/` pull request. */
function tasksG4RunManifestSetup(string $healthProbePath = '/'): array
{
    [$task, $repository] = tasksG4SetupTask(['name' => 'Cfg Repo', 'github_full_name' => 'acme/api']);
    $manifest = json_encode(['port' => 3000, 'health_probe_path' => $healthProbePath, 'cold_start' => 'npm start', 'checkout_refresh' => 'npm install']);

    tasksG4RunSetup($task, tasksG4AgentResult("Done.\n\n```preview_manifest\n{$manifest}\n```"));

    return [$repository->fresh(), $task->fresh()];
}

test('a setup opens a pull request with the .yak files once the repository is ready', function () {
    $snapshotAtOpening = 'not opened';
    Http::fake(function (Request $request) use (&$snapshotAtOpening) {
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/pulls')) {
            $snapshotAtOpening = Repository::where('slug', 'acme-app')->value('sandbox_snapshot');
        }

        return null;
    });
    fakeYakFiles([]);
    tasksG4FakeConfigPullRequests();
    // Another job corrects the CI system while the setup runs.
    Repository::updated(function (Repository $repository): void {
        if ($repository->wasChanged('setup_status') && $repository->setup_status === 'ready') {
            DB::table('repositories')->where('id', $repository->id)->update(['ci_system' => 'drone']);
        }
    });

    [$repository, $task] = tasksG4RunManifestSetup("/a`b|c\nd");

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($repository->preview_manifest['port'])->toBe(3000)
        ->and($snapshotAtOpening)->not->toBeNull()
        ->and($snapshotAtOpening)->not->toBe('not opened');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls')
        && $request['head'] === 'yak/setup-config'
        && $request['title'] === 'Add Yak config for Cfg Repo'
        && str_contains($request['body'], "Yak's setup task prepared the sandbox for this repository")
        && str_contains($request['body'], 'Yak already uses these values. Merging makes them reviewable here.')
        // A hostile health probe path stays in one table cell.
        && str_contains($request['body'], "| `.yak/preview.yml` | Port 3000, health probe `/a'b\\|c d`, start and refresh commands |"));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs') && str_contains((string) base64_decode((string) $request['content'], true) . $request['content'], 'ci: drone'));
});

test('a setup opens no pull request over existing or unreadable .yak files', function (?array $files) {
    if ($files !== null) {
        fakeYakFiles($files);
    }
    tasksG4FakeConfigPullRequests();

    [$repository, $task] = tasksG4RunManifestSetup();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($repository->preview_manifest)->not->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls'));
})->with([
    'config.yml exists' => [['config.yml' => "version: 1\n"]],
    '.yak cannot be read' => [null],
]);

test('a setup still succeeds and logs a warning when the pull request cannot be opened', function () {
    fakeYakFiles([]);
    tasksG4FakeConfigPullRequests(500);

    [$repository, $task] = tasksG4RunManifestSetup();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($repository->preview_manifest['port'])->toBe(3000)
        ->and($task->logs()->where('level', 'warning')->where('message', 'like', 'Could not open the .yak/ setup PR%')->exists())->toBeTrue();
});
