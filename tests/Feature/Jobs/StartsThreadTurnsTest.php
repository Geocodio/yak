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

class StartingJob
{
    use Queueable;
    use StartsThreadTurns;

    public ?string $failure = null;

    public bool $prepared = false;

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
    $this->job = new StartingJob($this->task);
    $this->job->withFakeQueueInteractions();
});

it('prepares the tree and writes the turn, naming its kind', function () {
    $sent = [];
    $this->fakes['commands']->shouldReceive('turn')->once()->andReturnUsing(function ($thread, $uuid, $text) use (&$sent) {
        $sent[] = $text;
    });

    $started = $this->job->start($this->repository);

    $run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    expect($started)->toBeTrue()
        ->and($this->job->prepared)->toBeTrue()
        ->and($sent)->toBe(['do the work'])
        ->and($run->kind)->toBe(TaskRunKind::Clarification)
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and($this->thread->refresh()->append_system_prompt)->not->toBeEmpty();
});

it('refreshes the GitHub token only when the turn is written, not again after the sandbox wake', function () {
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh')->once();
    app()->instance(ThreadGitHubCredentials::class, $credentials);

    $this->job->start($this->repository);

    expect($this->job->prepared)->toBeTrue();
});

it('records the stage timings on the turn it writes', function () {
    $this->job->queuedAt = now()->subSeconds(3);

    $this->job->start($this->repository);

    $run = TaskRun::query()->sole();
    expect($run->queue_wait_ms)->toBeGreaterThanOrEqual(3000)->toBeLessThan(10_000)
        ->and($run->sandbox_create_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($run->git_prepare_ms)->toBeInt()->toBeGreaterThanOrEqual(0);
});

it('releases when another turn runs on the thread', function () {
    app(ThreadTurns::class)->start($this->task, 'first', null, null);

    $started = $this->job->start($this->repository);

    expect($started)->toBeFalse();
    $this->job->assertReleased(30);
    expect($this->task->refresh()->status)->toBe(TaskStatus::Pending);
});

it('releases without starting a turn while the sandbox cannot wake', function () {
    fakeTurnCollaborators(wake: SandboxWake::waitingForSlot());

    $started = $this->job->start($this->repository);

    expect($started)->toBeFalse()
        ->and($this->job->prepared)->toBeFalse()
        ->and(TaskRun::query()->count())->toBe(0);
    $this->job->assertReleased(60);
});

it('leaves a turn that waits for an account to the driver', function () {
    fakeTurnCollaborators(slotFree: false);

    $started = $this->job->start($this->repository);

    expect($started)->toBeTrue()
        ->and(TaskRun::query()->sole()->turn_state)->toBe(TurnState::WaitingForAccount)
        ->and($this->thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForAccount);
    $this->job->assertNotReleased();
});

it('writes no turn and holds the job while a usage limit blocks the thread', function () {
    $this->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);

    $started = $this->job->start($this->repository);

    expect($started)->toBeFalse()
        ->and(TaskRun::query()->count())->toBe(0)
        ->and($this->task->refresh()->status)->toBe(TaskStatus::Pending);
    $this->job->assertReleased(300);
});

it('fails the task when the account is not usable', function () {
    $this->thread->update(['blocked_reason' => ThreadBlockReason::AccountExpired, 'blocked_at' => now()]);

    $started = $this->job->start($this->repository);

    expect($started)->toBeFalse()
        ->and($this->job->failure)->toContain('account_expired')
        ->and(TaskRun::query()->count())->toBe(0);
    $this->job->assertNotReleased();
});

it('fails the task with the missing-account message when no account is usable', function () {
    app()->forgetInstance(ClaudeAccountResolver::class);
    app()->offsetUnset(ClaudeAccountResolver::class);
    $this->thread->update(['claude_account_id' => null]);

    $started = $this->job->start($this->repository);

    expect($started)->toBeFalse()
        ->and($this->job->failure)->toBe('No Claude account is available. Ask an admin to add a Yak system account.');
});

it('marks each step of a first setup as it begins, with the branches it works on', function () {
    $this->repository->update(['default_branch' => 'develop']);
    $job = new class($this->task) extends StartingJob
    {
        public function start(Repository $repository): bool
        {
            return $this->startThreadTurn($repository, TaskRunKind::Initial, fn (Thread $thread): string => 'do the work', function (SandboxShell $shell, Thread $thread): void {
                $thread->forceFill(['branch' => 'yak/fix-footer-links'])->save();
            });
        }
    };
    $job->withFakeQueueInteractions();

    $job->start($this->repository);

    $events = ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'setup')->orderBy('sequence')->pluck('payload')->all();
    expect(array_map(fn (array $event): array => [$event['step'], $event['branch']], $events))->toBe([
        ['sandbox', null],
        ['checkout', 'develop'],
        ['agent', 'yak/fix-footer-links'],
    ]);
    // Each step carries its own time to the millisecond, for setup lengths in tenths of a second.
    expect($events[0]['at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}[+-]\d{2}:\d{2}$/');
});

it('has no checkout step in a workspace, which holds files without a remote', function () {
    $this->repository->update(['is_workspace' => true]);

    $this->job->start($this->repository);

    expect(ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'setup')->orderBy('sequence')->pluck('payload')->pluck('step')->all())->toBe(['sandbox', 'agent']);
});

it('sends no setup steps for a thread that ran before', function () {
    TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);

    $this->job->start($this->repository);

    expect(ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'setup')->count())->toBe(0);
});

it('starts a turn whose prompt and system prompt are longer than 64 KB', function () {
    $this->repository->update(['agent_instructions' => str_repeat('Run the tests. ', 4000)]);
    $prompt = str_repeat('Fix the import. ', 5000);
    $job = new class($this->task, $prompt) extends StartingJob
    {
        public function __construct(YakTask $task, private string $prompt)
        {
            parent::__construct($task);
        }

        public function start(Repository $repository): bool
        {
            return $this->startThreadTurn($repository, TaskRunKind::Initial, fn (Thread $thread): string => $this->prompt, function (): void {});
        }
    };
    $job->withFakeQueueInteractions();

    $started = $job->start($this->repository);

    expect($job->failure)->toBeNull()
        ->and($started)->toBeTrue()
        ->and(strlen((string) $this->thread->refresh()->append_system_prompt))->toBeGreaterThan(65_535)
        ->and(strlen((string) TaskRun::query()->where('thread_id', $this->thread->id)->sole()->prompt))->toBeGreaterThan(65_535);
});
