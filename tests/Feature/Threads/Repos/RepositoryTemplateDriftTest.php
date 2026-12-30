<?php

use App\DataTransferObjects\SandboxWake;
use App\DataTransferObjects\TaskStop;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\PrepareTeleportUpJob;
use App\Jobs\RetryThreadRestoreJob;
use App\Jobs\RunYakJob;
use App\Jobs\SetupYakJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSandboxProvisioner;
use App\Services\Threads\Repos\RepositorySetupProgress;
use App\Services\Threads\Repos\ThreadsAwaitingRepository;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Teleport/CliTestHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Process::fake(['*' => Process::result(exitCode: 0)]);
    Queue::fake();
    config(['yak.sandbox.base_version' => 10]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_base_version' => 9]);
});

function runEnsureRepoReady(YakTask $task): bool
{
    $job = new class
    {
        public ?YakTask $task = null;

        public bool $failed = false;

        public function fail(Throwable $e): void
        {
            $this->failed = true;
        }
    };
    $job->task = $task;
    $reachedJob = false;

    (new EnsureRepoReady)->handle($job, function () use (&$reachedJob) {
        $reachedJob = true;
    });

    expect($job->failed)->toBeFalse();

    return $reachedJob;
}

function startThreadWithFirstMessage(): Thread
{
    $user = User::factory()->create();
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id]);

    return app(ThreadStarter::class)->start($user, 'acme/widgets', TaskMode::Fix, 'Fix the login bug', null, null);
}

it('makes a thread wait on a stale template and dispatches one Setup task', function () {
    $first = startThreadWithFirstMessage();
    $second = startThreadWithFirstMessage();

    foreach ([$first, $second] as $thread) {
        $task = $thread->tasks()->firstOrFail();
        $task->update(['status' => TaskStatus::Running]);

        expect(runEnsureRepoReady($task))->toBeFalse();
        expect($task->fresh()->status)->toBe(TaskStatus::Pending);
        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
        expect(ThreadNoticeData::for($thread->fresh())['kind'])->toBe('waiting_for_repository');
    }

    Queue::assertPushed(SetupYakJob::class, 1);
    expect(YakTask::query()->where('mode', TaskMode::Setup)->count())->toBe(1);
    expect($this->repository->fresh()->sandbox_snapshot)->toBeNull();
});

it('starts the first turn with the original message once setup succeeds', function () {
    $thread = startThreadWithFirstMessage();
    $task = $thread->tasks()->firstOrFail();
    $task->update(['status' => TaskStatus::Running]);
    runEnsureRepoReady($task);
    Queue::assertPushed(RunYakJob::class, 1);
    // The first job has ended, so its uniqueness lock is gone.
    Queue::releaseUniqueJobLocks();

    $this->repository->update(['setup_status' => 'running']);
    $this->repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl/ready', 'sandbox_base_version' => 10]);

    expect($thread->fresh()->blocked_reason)->toBeNull();
    Queue::assertPushed(RunYakJob::class, 2);
    expect($task->fresh()->description)->toBe('Fix the login bug')->and($task->fresh()->status)->toBe(TaskStatus::Pending);
});

it('does not clone a stale template when a teleport up restores the sandbox', function () {
    $thread = Thread::factory()->destroyed()->create(['repo' => 'acme/widgets', 'branch' => 'yak/up']);
    [$device] = makeDevice();
    $teleport = Teleport::factory()->up()->inState(TeleportState::Preparing)->create([
        'thread_id' => $thread->id,
        'device_id' => $device->id,
        'session_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
        'payload' => ['prepare_started_at' => now()->toIso8601String()],
    ]);

    $job = new PrepareTeleportUpJob($teleport->id);
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased((int) config('yak.teleport.slot_poll_seconds', 5));
    expect($teleport->refresh()->state)->toBe(TeleportState::Preparing);
    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
    expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
    Queue::assertPushed(SetupYakJob::class, 1);
});

it('does not clone while a setup is already rebuilding the template', function () {
    $this->repository->update(['sandbox_snapshot' => null, 'sandbox_base_version' => null, 'setup_status' => 'running']);
    $thread = Thread::factory()->destroyed()->create(['repo' => 'acme/widgets']);

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->ready)->toBeFalse()->and($wake->restoring)->toBeTrue();
    Queue::assertNotPushed(SetupYakJob::class);
});

it('keeps the repository wait on a turn whose sandbox waits for the template', function () {
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForRepository, 'blocked_at' => now()])->save();
    $fakes = fakeTurnCollaborators(wake: SandboxWake::restoring());
    $fakes['commands']->shouldNotReceive('turn');

    $run = app(ThreadTurns::class)->start($task, 'go', null, null);

    expect($run->turn_state)->toBe(TurnState::WaitingForSandbox)
        ->and($thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
});

it('queues a message on a thread that has already run while its repository is rebuilt', function () {
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet', 'blocked_reason' => ThreadBlockReason::WaitingForRepository, 'blocked_at' => now()])->save();

    $result = app(ThreadMessageSender::class)->send($thread, User::factory()->create(), new ThreadMessageInput('Use the staging bucket', null, null, null, MessageDelivery::AfterTurn, null));

    expect($result->status)->toBe('queued');
});

it('still refuses a message on a thread that never started', function () {
    $thread = Thread::factory()->create(['blocked_reason' => ThreadBlockReason::WaitingForRepository]);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    expect(fn () => app(ThreadMessageSender::class)->send($thread, User::factory()->create(), new ThreadMessageInput('hi', null, null, null, MessageDelivery::Steer, null)))
        ->toThrow(ThreadActionRefused::class, 'This thread has not started yet.');
});

it('does not clone a stale template for a child in another repository', function () {
    Repository::factory()->create(['slug' => 'acme/other', 'sandbox_base_version' => 9]);
    $parent = Thread::factory()->create(['repo' => 'acme/widgets', 'sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Implement, 'repo' => 'acme/other']);

    app(ChildSandboxProvisioner::class)->provision($child);

    $child->refresh();
    expect($child->sandbox_state)->toBe(ThreadSandboxState::None)
        ->and($child->queued_for_slot_at)->not->toBeNull()
        ->and($child->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
    Queue::assertPushed(SetupYakJob::class, 1);
});

/**
 * The repository after its template was invalidated and the setup that should rebuild it failed at once on the
 * Claude account's usage limit, which resets at 13:00 UTC.
 */
function failSetupOnUsageLimit(Repository $repository): YakTask
{
    $setup = YakTask::factory()->create(['repo' => $repository->slug, 'mode' => TaskMode::Setup]);
    $setup->update(['status' => TaskStatus::Failed, 'error_log' => 'The Claude account has reached its usage limit', 'completed_at' => now()]);
    $setup->recordStop(TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-17 13:00:00', 'UTC')));
    $repository->update(['setup_task_id' => $setup->id, 'setup_status' => 'failed']);

    return $setup;
}

function assertCopiedNoContainer(): void
{
    Process::assertDidntRun(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'incus copy'));
}

it('waits for setup instead of restoring from the base image when the last setup failed on a usage limit, and resumes once setup succeeds', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:49:00', 'UTC'));
    config(['yak.sandbox.base_version' => 14]);
    $this->repository->update(['sandbox_snapshot' => null, 'sandbox_base_version' => null]);
    failSetupOnUsageLimit($this->repository);
    $thread = Thread::factory()->destroyed()->create(['repo' => 'acme/widgets', 'branch' => 'yak/up']);

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);
    $notice = ThreadNoticeData::for($thread->fresh());

    // The thread waits and says why, in plain words, with a link to the failed run.
    expect($wake->ready)->toBeFalse()->and($wake->restoring)->toBeTrue()
        ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositorySetupFailed)
        ->and($notice['body'])->toBe("Yak can't set up a sandbox for this thread yet. The repository's sandbox needs a fresh setup, and the setup can't run right now because the Claude account hit its usage limit (resets 13:00 UTC). Yak continues when the setup has run.")
        ->and($notice['failedSetupRunUrl'])->not->toBeNull();

    // Waking again neither copies the base image nor starts a setup that would hit the same limit.
    app(ThreadSandbox::class)->ensureAwake($thread->fresh());
    app(ThreadsAwaitingRepository::class)->rerunAfterUsageLimit();
    Queue::assertNotPushed(SetupYakJob::class);
    assertCopiedNoContainer();

    // After the reset the setup runs again by itself, and once it succeeds the restore continues.
    $this->travelTo(CarbonImmutable::parse('2026-12-17 13:01:00', 'UTC'));
    app(ThreadsAwaitingRepository::class)->rerunAfterUsageLimit();
    Queue::assertPushed(SetupYakJob::class, 1);
    expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);

    $this->repository->refresh()->update(['setup_status' => 'running']);
    $this->repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl-acme-widgets/v14', 'sandbox_base_version' => 14]);

    Queue::assertPushed(RetryThreadRestoreJob::class, fn (RetryThreadRestoreJob $job): bool => $job->thread->is($thread));
});

it('starts one setup for a repository without a template whose setup did not fail', function () {
    $this->repository->update(['sandbox_snapshot' => null, 'sandbox_base_version' => null, 'setup_status' => 'ready']);
    $thread = Thread::factory()->destroyed()->create(['repo' => 'acme/widgets']);

    app(ThreadSandbox::class)->ensureAwake($thread);
    app(ThreadSandbox::class)->ensureAwake($thread->fresh());

    expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
    Queue::assertPushed(SetupYakJob::class, 1);
    assertCopiedNoContainer();
});

it('starts no setup for a sub-thread in another repository whose setup failed, however often it is provisioned', function () {
    Repository::factory()->create(['slug' => 'acme/other', 'sandbox_snapshot' => null, 'sandbox_base_version' => null, 'setup_status' => 'failed']);
    $parent = Thread::factory()->create(['repo' => 'acme/widgets', 'sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Implement, 'repo' => 'acme/other']);

    foreach (range(1, 3) as $attempt) {
        app(ChildSandboxProvisioner::class)->provision($child->fresh());
    }

    expect($child->fresh()->blocked_reason)->toBe(ThreadBlockReason::RepositorySetupFailed);
    Queue::assertNotPushed(SetupYakJob::class);
});

it('keeps the failed setup on a turn whose sandbox waits for the template', function () {
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::RepositorySetupFailed, 'blocked_at' => now()])->save();
    $fakes = fakeTurnCollaborators(wake: SandboxWake::restoring());
    $fakes['commands']->shouldNotReceive('turn');

    app(ThreadTurns::class)->start($task, 'go', null, null);

    expect($thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::RepositorySetupFailed);
});

it('does not restore the sandbox of a closed thread when setup succeeds', function () {
    $this->repository->update(['sandbox_snapshot' => null, 'sandbox_base_version' => null, 'setup_status' => 'running']);
    Thread::factory()->destroyed()->closed()->create(['repo' => 'acme/widgets', 'blocked_reason' => ThreadBlockReason::WaitingForRepository, 'blocked_at' => now()]);

    $this->repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl/ready', 'sandbox_base_version' => 10]);

    Queue::assertNotPushed(RetryThreadRestoreJob::class);
});

it('reads a reset time earlier in the day than the stop as the next day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 22:30:00', 'UTC'));
    $setup = failSetupOnUsageLimit($this->repository);
    $setup->recordStop(TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-18 02:00:00', 'UTC')));

    expect(RepositorySetupProgress::usageLimitResetsAt($this->repository->fresh())?->toIso8601String())->toBe('2026-12-18T02:00:00+00:00');
});

it('hands a teleport over with the setup notice instead of failing when the repository has no template', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:49:00', 'UTC'));
    config(['yak.sandbox.base_version' => 14]);
    $this->repository->update(['sandbox_snapshot' => null, 'sandbox_base_version' => null]);
    failSetupOnUsageLimit($this->repository);
    [$device] = makeDevice();
    $thread = Thread::factory()->destroyed()->ownedByDevice($device->id)->create(['repo' => 'acme/widgets', 'branch' => 'yak/up', 'blocked_reason' => ThreadBlockReason::RepositorySetupFailed, 'blocked_at' => now()]);
    $teleport = Teleport::factory()->up()->inState(TeleportState::Preparing)->create([
        'thread_id' => $thread->id,
        'device_id' => $device->id,
        'session_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
        'payload' => ['prepare_started_at' => now()->toIso8601String()],
    ]);

    $job = new PrepareTeleportUpJob($teleport->id);
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $restore = collect($teleport->refresh()->progress)->firstWhere('step', 'restore');

    expect($teleport->failure_message)->toBeNull()
        ->and($teleport->payload['result']['sandbox_state'])->toBe('waiting_for_repository')
        ->and($restore['status'])->toBe('waiting')
        ->and($restore['detail'])->toContain('the Claude account hit its usage limit (resets 13:00 UTC)')
        ->and($thread->fresh()->owner_side)->toBe(ThreadOwnerSide::Yak);
    assertCopiedNoContainer();
    Queue::assertNotPushed(SetupYakJob::class);
});

it('names another setup failure and points to the failed run', function () {
    $setup = YakTask::factory()->create(['repo' => 'acme/widgets', 'mode' => TaskMode::Setup]);
    $setup->update(['status' => TaskStatus::Failed, 'error_log' => ".yak/setup.sh failed (exit 1): composer install\nmore output", 'completed_at' => now()]);
    $this->repository->update(['sandbox_snapshot' => null, 'setup_task_id' => $setup->id, 'setup_status' => 'failed']);

    expect(RepositorySetupProgress::waitingNotice($this->repository->fresh(), 'acme/widgets'))
        ->toBe("Yak can't set up a sandbox for this thread yet. The repository's sandbox needs a fresh setup, and the last setup failed: .yak/setup.sh failed (exit 1): composer install. Open the failed setup run to see why. Yak continues when the setup has run.")
        ->and(RepositorySetupProgress::usageLimitResetsAt($this->repository->fresh()))->toBeNull();
});

it('names the day when the limit that stopped the setup resets on another one', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:49:00', 'UTC'));
    $setup = failSetupOnUsageLimit($this->repository);
    $setup->update(['stop_summary' => TaskStop::claudeAccountUnavailable(false, '', CarbonImmutable::parse('2026-12-23 13:00:00', 'UTC'))->summary]);

    expect(RepositorySetupProgress::failureReason($this->repository->fresh()))->toEndWith('(resets 13:00 UTC on 23 December 2026)');
});
