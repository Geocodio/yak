<?php

use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Threads\SetupScriptHash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Process::fake(['*' => Process::result(exitCode: 0)]);
});

/**
 * Runs the middleware for the task.
 *
 * @return object{isPassed: bool, failMessage: ?string}
 */
function tasksG4Gate(YakTask $task): object
{
    $job = new class
    {
        public ?YakTask $task = null;

        public bool $isPassed = false;

        public ?string $failMessage = null;

        public function fail(Throwable $exception): void
        {
            $this->failMessage = $exception->getMessage();
        }
    };
    $job->task = $task;
    (new EnsureRepoReady)->handle($job, function () use ($job): void {
        $job->isPassed = true;
    });

    return $job;
}

/** A task without a thread, such as a review, is failed and resumed after setup. */
function tasksG4ThreadlessTask(string $repo, array $attributes = []): YakTask
{
    return YakTask::factory()->pending()->create(['repo' => $repo, 'mode' => TaskMode::Review, 'source' => 'slack', ...$attributes]);
}

/** A repository with a current template, built from these files on the default branch. */
function tasksG4BuiltRepository(?string $builtScript = "composer install\n", ?string $builtManifest = null): Repository
{
    return Repository::factory()->create([
        'slug' => 'acme/app',
        'github_full_name' => 'acme/app',
        'setup_script_hash' => SetupScriptHash::forContents($builtScript),
        'preview_manifest_hash' => SetupScriptHash::forContents($builtManifest),
    ]);
}

function tasksG4FakeDefaultBranch(?string $script, string $manifest = "port: 80\n"): void
{
    config()->set('yak.channels.github.installation_id', 12345);
    GitHubInstallationToken::create(['installation_id' => 12345, 'token' => 'ghs_fake', 'expires_at' => now()->addHour()]);
    $file = fn (string $contents) => Http::response($contents, 200, ['Content-Length' => (string) strlen($contents)]);
    Http::fake([
        'api.github.com/repos/acme/app/contents/.yak/setup.sh*' => $script === null ? Http::response(['message' => 'Not Found'], 404) : $file($script),
        'api.github.com/repos/acme/app/contents/.yak/preview.yml*' => $file($manifest),
    ]);
}

test('a ready repository, a workspace and a job without a task pass through', function () {
    config()->set('yak.sandbox.base_version', 2);
    Repository::factory()->create(['slug' => 'acme/current', 'sandbox_base_version' => 2]);
    Repository::where('slug', Repository::WORKSPACE_SLUG)->sole()->update(['sandbox_snapshot' => null]);

    foreach (['acme/current', Repository::WORKSPACE_SLUG] as $slug) {
        $job = tasksG4Gate(tasksG4ThreadlessTask($slug));
        expect($job->isPassed)->toBeTrue()->and($job->failMessage)->toBeNull();
    }

    $isPassed = false;
    (new EnsureRepoReady)->handle(new stdClass, function () use (&$isPassed): void {
        $isPassed = true;
    });
    expect($isPassed)->toBeTrue();
    Queue::assertNothingPushed();
});

test('a task for a repository that does not exist is refused and fails', function () {
    $task = tasksG4ThreadlessTask('acme/ghost');

    $job = tasksG4Gate($task);

    expect($job->isPassed)->toBeFalse()
        ->and($job->failMessage)->toContain('not found')
        ->and($task->fresh()->status)->toBe(TaskStatus::Failed);
});

test('a task without a thread on a repository without a template is failed to resume after setup', function (string $setupStatus, int $setups) {
    Repository::factory()->create(['slug' => 'acme/never', 'setup_status' => $setupStatus, 'sandbox_snapshot' => null]);
    $task = tasksG4ThreadlessTask('acme/never');

    $job = tasksG4Gate($task);

    $task->refresh();
    expect($job->isPassed)->toBeFalse()
        ->and($job->failMessage)->toContain('has no workspace yet')
        ->and($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toBe('Repository has no workspace yet; setup started.')
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->resume_after_setup_at)->not->toBeNull()
        ->and($task->stop_kind)->toBe(StopKind::YakRetrying);
    Queue::assertPushed(SetupYakJob::class, $setups);
    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $sent): bool => $sent->task->is($task)
        && $sent->type === NotificationType::Retry
        && $sent->message === $task->stop_summary);
})->with([
    'a failed setup starts another' => ['failed', 1],
    'a running setup is enough' => ['running', 0],
    'a pending setup is enough' => ['pending', 0],
]);

test('a refused system task sends no notification', function () {
    Repository::factory()->pendingSetup()->create(['slug' => 'acme/system']);

    tasksG4Gate(tasksG4ThreadlessTask('acme/system', ['source' => 'system']));

    Queue::assertNotPushed(SendNotificationJob::class);
});

test('a job that fails after the refusal does not notify a second time', function (?string $setupStatus) {
    if ($setupStatus !== null) {
        Repository::factory()->create(['slug' => 'acme/parked', 'setup_status' => $setupStatus, 'sandbox_snapshot' => null]);
    }
    $task = tasksG4ThreadlessTask('acme/parked', ['mode' => TaskMode::Fix, 'thread_id' => null, 'source' => 'linear']);
    $task->update(['thread_id' => null]);

    tasksG4Gate($task);
    (new RunYakJob($task))->failed(new RuntimeException('refused'));

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertPushed(SendNotificationJob::class, 1);
})->with(['parked for setup' => ['running'], 'refused' => [null]]);

test('a template from an older base image is rebuilt and the task waits for it', function (?int $storedVersion, string $label) {
    config()->set('yak.sandbox.base_version', 2);
    $repository = Repository::factory()->create(['slug' => 'acme/stale', 'sandbox_base_version' => $storedVersion]);
    $task = tasksG4ThreadlessTask('acme/stale');

    $job = tasksG4Gate($task);

    $setup = YakTask::where('mode', TaskMode::Setup)->sole();
    expect($job->isPassed)->toBeFalse()
        ->and($job->failMessage)->toContain("Sandbox base image updated ({$label} → v2)")
        ->and($job->failMessage)->toContain("fresh Setup task (#{$setup->id})")
        ->and($task->fresh()->error_log)->toBe($job->failMessage)
        ->and($task->fresh()->resume_after_setup_at)->not->toBeNull()
        ->and($repository->fresh()->sandbox_snapshot)->toBeNull()
        ->and($repository->fresh()->sandbox_base_version)->toBeNull()
        ->and($repository->fresh()->setup_status)->toBe('pending');
    Queue::assertPushed(SetupYakJob::class, fn (SetupYakJob $queued): bool => $queued->task->is($setup) && $queued->task->repo === 'acme/stale');
    Queue::assertPushed(SendNotificationJob::class, 1);
})->with([
    'an older version' => [1, 'v1'],
    'before versions' => [null, 'legacy (unversioned)'],
]);

test('a changed template input rebuilds the template for a task without a thread', function () {
    tasksG4FakeDefaultBranch("composer install\n");
    tasksG4BuiltRepository(builtScript: "composer install --old\n");
    $task = tasksG4ThreadlessTask('acme/app');

    $job = tasksG4Gate($task);

    expect($job->failMessage)->toStartWith('.yak/setup.sh changed. A fresh Setup task (#')
        ->and($task->fresh()->resume_after_setup_at)->not->toBeNull()
        ->and($task->fresh()->stop_kind)->toBe(StopKind::YakRetrying);
    Queue::assertPushed(SetupYakJob::class, 1);
});

test('a thread task waits while a changed template input is rebuilt', function (?string $builtScript, ?string $builtManifest, string $changed) {
    tasksG4FakeDefaultBranch("composer install\n", "port: 80\napps:\n  - name: web\n    default: true\n  - name: api\n");
    $repository = tasksG4BuiltRepository($builtScript, $builtManifest);
    $task = YakTask::factory()->pending()->create(['repo' => 'acme/app', 'source' => 'slack']);

    $job = tasksG4Gate($task);

    expect($job->isPassed)->toBeFalse()
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository)
        ->and($repository->fresh()->setup_status)->toBe('pending')
        ->and(YakTask::where('mode', TaskMode::Setup)->sole()->description)->toContain("({$changed} changed)");
    Queue::assertPushed(SetupYakJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, 1);
})->with([
    'the setup script' => ["composer install --old\n", null, '.yak/setup.sh'],
    'the preview config' => ["composer install\n", "port: 80\n", '.yak/preview.yml'],
]);

test('unchanged, missing or not yet recorded template inputs do not rebuild', function (?string $script, ?string $builtManifest) {
    tasksG4FakeDefaultBranch($script);
    tasksG4BuiltRepository(builtManifest: $builtManifest);

    $job = tasksG4Gate(tasksG4ThreadlessTask('acme/app'));

    expect($job->isPassed)->toBeTrue()->and($job->failMessage)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'unchanged' => ["composer install\n", "port: 80\n"],
    'no script on the default branch' => [null, "port: 80\n"],
    'no preview fingerprint yet' => ["composer install\n", null],
]);

test('thread tasks wait for the first template, tell the starter once and start when it is built', function (string $setupStatus, int $setups) {
    $repository = Repository::factory()->create(['slug' => 'acme/fresh', 'setup_status' => $setupStatus, 'sandbox_snapshot' => null]);
    $first = YakTask::factory()->pending()->create(['repo' => 'acme/fresh', 'source' => 'slack', 'sandbox_host' => 'local']);
    $second = YakTask::factory()->pending()->create(['repo' => 'acme/fresh', 'source' => 'slack', 'thread_id' => $first->thread_id]);

    foreach ([$first, $second] as $task) {
        $job = tasksG4Gate($task);
        expect($job->isPassed)->toBeFalse()->and($job->failMessage)->toBeNull();
    }

    expect($first->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($first->fresh()->sandbox_host)->toBeNull()
        ->and($first->fresh()->resume_after_setup_at)->toBeNull()
        ->and($first->thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
    Queue::assertPushed(SetupYakJob::class, $setups);
    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $sent): bool => $sent->type === NotificationType::Retry
        && $sent->stop?->kind === StopKind::YakRetrying);

    $repository->refresh()->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl/ready']);

    expect($first->thread->fresh()->blocked_reason)->toBeNull();
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $queued): bool => $queued->task->is($first));
})->with([
    'after a failed setup, which starts again' => ['failed', 1],
    'while a setup runs' => ['running', 0],
]);

test('a task that cannot go back to pending is failed to resume after setup, also with a thread', function () {
    Repository::factory()->create(['slug' => 'acme/retrying', 'setup_status' => 'failed', 'sandbox_snapshot' => null]);
    $task = YakTask::factory()->retrying()->create(['repo' => 'acme/retrying', 'source' => 'slack']);

    tasksG4Gate($task);

    expect($task->thread_id)->not->toBeNull()
        ->and($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->resume_after_setup_at)->not->toBeNull()
        ->and($task->fresh()->stop_kind)->toBe(StopKind::YakRetrying);
    Queue::assertPushed(SetupYakJob::class, 1);
});

test('a cancelled task is refused and not resumed', function () {
    Repository::factory()->create(['slug' => 'acme/stuck', 'setup_status' => 'failed', 'sandbox_snapshot' => null]);
    $task = tasksG4ThreadlessTask('acme/stuck', ['status' => TaskStatus::Cancelled]);

    $job = tasksG4Gate($task);

    expect($job->failMessage)->not->toBeNull()
        ->and($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($task->fresh()->resume_after_setup_at)->toBeNull()
        ->and($task->fresh()->stop_kind)->toBe(StopKind::YakStopped);
    Queue::assertNotPushed(SetupYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, 1);
});

test('a task parked just as setup finishes is retried at once', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/race', 'setup_status' => 'running', 'sandbox_snapshot' => null]);
    $task = tasksG4ThreadlessTask('acme/race', ['source' => 'dashboard']);
    YakTask::updated(function (YakTask $updated) use ($repository): void {
        if ($updated->resume_after_setup_at !== null) {
            Repository::whereKey($repository->id)->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'snap']);
        }
    });

    tasksG4Gate($task);

    expect($task->fresh()->resume_after_setup_at)->toBeNull()
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakReviewJob::class, 1);
    Queue::assertNotPushed(SetupYakJob::class);
});
