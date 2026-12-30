<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\SandboxWake;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\Concerns\StartsThreadTurns;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Queue\Queueable;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** The smallest job that starts a turn. */
class TurnsStartingJob
{
    use Queueable;
    use StartsThreadTurns;

    public ?string $failure = null;

    public bool $prepared = false;

    public ?string $branch = null;

    public int $timeout = 900;

    public CarbonImmutable $queuedAt;

    public function __construct(public YakTask $task)
    {
        $this->queuedAt = CarbonImmutable::now();
    }

    public function start(Repository $repository): bool
    {
        return $this->startThreadTurn(
            $repository,
            TaskRunKind::Clarification,
            fn (Thread $thread): string => 'do the work',
            function (SandboxShell $shell, Thread $thread): void {
                $this->prepared = true;

                if ($this->branch !== null) {
                    $thread->forceFill(['branch' => $this->branch])->save();
                }
            },
        );
    }

    private function handleError(string $message): void
    {
        $this->failure = $message;
    }
}

beforeEach(function () {
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn')->byDefault();
    [$this->thread, $this->task] = threadWithTask();
    $this->task->update(['source' => 'manual']);
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    $this->repository = Repository::factory()->create(['slug' => $this->task->repo]);
    $this->job = new TurnsStartingJob($this->task);
    $this->job->withFakeQueueInteractions();
});

/** @return list<array<string, mixed>> */
function turnsSetupSteps(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'setup')->orderBy('sequence')->pluck('payload')->all();
}

it('prepares the tree, writes the turn of its kind with its timings and refreshes the GitHub token once', function () {
    $sent = [];
    $this->fakes['commands']->shouldReceive('turn')->once()->andReturnUsing(function ($thread, $uuid, $text) use (&$sent) {
        $sent[] = $text;
    });
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh')->once();
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    $this->job->queuedAt = CarbonImmutable::now()->subSeconds(3);

    $started = $this->job->start($this->repository);

    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    expect($started)->toBeTrue()
        ->and($this->job->prepared)->toBeTrue()
        ->and($sent)->toBe(['do the work'])
        ->and($run->kind)->toBe(TaskRunKind::Clarification)
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and($run->queue_wait_ms)->toBe(3000)
        ->and($run->sandbox_create_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($run->git_prepare_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($this->thread->refresh()->append_system_prompt)->not->toBeEmpty();
});

it('releases when another turn runs on the thread', function () {
    app(ThreadTurns::class)->start($this->task, 'first', null, null);

    expect($this->job->start($this->repository))->toBeFalse()
        ->and($this->task->refresh()->status)->toBe(TaskStatus::Pending);
    $this->job->assertReleased(30);
});

it('releases without preparing anything while the sandbox cannot wake', function () {
    fakeTurnCollaborators(wake: SandboxWake::waitingForSlot());

    expect($this->job->start($this->repository))->toBeFalse()
        ->and($this->job->prepared)->toBeFalse()
        ->and(TaskRun::query()->count())->toBe(0);
    $this->job->assertReleased(60);
});

it('leaves a turn that waits for an account to the driver', function () {
    fakeTurnCollaborators(slotFree: false);

    expect($this->job->start($this->repository))->toBeTrue()
        ->and(TaskRun::query()->sole()->turn_state)->toBe(TurnState::WaitingForAccount)
        ->and($this->thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForAccount);
    $this->job->assertNotReleased();
});

it('writes no turn and holds the job while a usage limit blocks the thread', function () {
    $this->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);

    expect($this->job->start($this->repository))->toBeFalse()
        ->and(TaskRun::query()->count())->toBe(0)
        ->and($this->task->refresh()->status)->toBe(TaskStatus::Pending);
    $this->job->assertReleased(300);
});

it('fails the task when the account of the thread is not usable', function () {
    $this->thread->update(['blocked_reason' => ThreadBlockReason::AccountExpired, 'blocked_at' => now()]);

    expect($this->job->start($this->repository))->toBeFalse()
        ->and($this->job->failure)->toContain('account_expired')
        ->and(TaskRun::query()->count())->toBe(0);
    $this->job->assertNotReleased();
});

it('fails the task with the missing-account message when no account is usable', function () {
    app()->forgetInstance(ClaudeAccountResolver::class);
    app()->offsetUnset(ClaudeAccountResolver::class);
    $this->thread->update(['claude_account_id' => null]);

    expect($this->job->start($this->repository))->toBeFalse()
        ->and($this->job->failure)->toBe('No Claude account is available. Ask an admin to add a Yak system account.');
});

it('marks each step of a first setup as it begins, with the branches it works on', function () {
    $this->repository->update(['default_branch' => 'develop']);
    $this->job->branch = 'yak/fix-footer-links';

    $this->job->start($this->repository);

    $steps = turnsSetupSteps($this->thread);
    expect(array_map(fn (array $step): array => [$step['step'], $step['branch']], $steps))->toBe([
        ['sandbox', null],
        ['checkout', 'develop'],
        ['agent', 'yak/fix-footer-links'],
    ])->and($steps[0]['at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}[+-]\d{2}:\d{2}$/');
});

it('has no checkout step in a workspace, which holds files without a remote', function () {
    $this->repository->update(['is_workspace' => true]);

    $this->job->start($this->repository);

    expect(array_column(turnsSetupSteps($this->thread), 'step'))->toBe(['sandbox', 'agent']);
});

it('sends no setup steps for a thread that ran before', function () {
    TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);

    expect($this->job->start($this->repository))->toBeTrue()
        ->and(turnsSetupSteps($this->thread))->toBe([]);
});
