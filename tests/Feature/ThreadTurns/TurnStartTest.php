<?php

use App\DataTransferObjects\ResolvedAccount;
use App\DataTransferObjects\SandboxWake;
use App\Enums\ClaudeAccountWork;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Concerns\ReportsMissingAccount;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\HeldStepWaits;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

it('starts a runner, sends the turn and takes the sandbox lock, and refuses a second turn meanwhile', function (): void {
    [$thread, $task, $account] = threadWithTask();
    $fakes = fakeTurnCollaborators();
    $fakes['resolver']->shouldNotReceive('forNewThread');
    $sent = [];
    $fakes['commands']->shouldReceive('startRunner')->once()->andReturnUsing(function () use (&$sent): void {
        $sent[] = 'start_runner';
    });
    $fakes['commands']->shouldReceive('turn')->once()->andReturnUsing(function (Thread $thread, string $uuid, string $text) use (&$sent): void {
        $sent[] = $text;
    });

    $run = app(ThreadTurns::class)->start($task, 'fix the bug', null, null);

    expect($sent)->toBe(['start_runner', 'fix the bug'])
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and($run->thread_id)->toBe($thread->id)
        ->and($run->claude_account_id)->toBe($account->id)
        ->and($thread->refresh()->lock_holder)->toBe(ThreadLockHolder::Sandbox)
        ->and($thread->lock_turn_id)->toBe((string) $run->id)
        ->and($thread->owner_user_id)->toBeNull()
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->sole()->kind)->toBe(TurnMessageKind::Prompt)
        ->and(fn () => app(ThreadTurns::class)->start($task, 'two', null, null))->toThrow(ThreadBusy::class);
});

it('only changes the model and sends the turn when the runner is idle', function (): void {
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet'])->save();
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldNotReceive('startRunner');
    $commands->shouldReceive('setModel')->once()->with(Mockery::any(), 'opus');
    $commands->shouldReceive('turn')->once();

    $run = app(ThreadTurns::class)->start($task, 'next', null, 'opus');

    expect($run->turn_state)->toBe(TurnState::Running)->and($run->model)->toBe('opus');
});

it('sends nothing while the turn has to wait', function (): void {
    $cases = [
        'no account slot' => [false, null, null, TurnState::WaitingForAccount, ThreadBlockReason::WaitingForAccount],
        'no sandbox slot' => [true, SandboxWake::waitingForSlot(), null, TurnState::WaitingForSandbox, ThreadBlockReason::WaitingForSandbox],
        'blocked account' => [true, null, ThreadBlockReason::UsageLimit, TurnState::Pending, ThreadBlockReason::UsageLimit],
    ];

    foreach ($cases as $case => [$slotFree, $wake, $blockedBefore, $state, $reason]) {
        [$thread, $task] = threadWithTask();
        $thread->forceFill(['blocked_reason' => $blockedBefore])->save();
        $commands = fakeTurnCollaborators($slotFree, $wake)['commands'];
        $commands->shouldNotReceive('startRunner');
        $commands->shouldNotReceive('turn');

        $run = app(ThreadTurns::class)->start($task, 'go', null, null);

        expect($run->turn_state)->toBe($state, $case)
            ->and($thread->refresh()->blocked_reason)->toBe($reason, $case);
    }
});

it('resolves and stores an account for a thread without one', function (): void {
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['claude_account_id' => null, 'model' => null])->save();
    $account = ClaudeAccount::factory()->create();
    $fakes = fakeTurnCollaborators();
    $fakes['resolver']->shouldReceive('forNewThread')->once()->andReturn(new ResolvedAccount($account, 'opus'));
    $fakes['commands']->shouldReceive('startRunner', 'turn');

    app(ThreadTurns::class)->start($task, 'go', null, null);

    expect($thread->refresh()->claude_account_id)->toBe($account->id)->and($thread->model)->toBe('opus');
});

it("prepends Yak's own queued notes to the prompt", function (): void {
    [, $task] = threadWithTask();
    PendingSteeringMessage::create(['root_task_id' => $task->id, 'text' => 'and the footer', 'source' => 'system', 'mode' => 'queue']);
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('startRunner');
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), Mockery::any(), "- and the footer\n\ngo");

    app(ThreadTurns::class)->start($task, 'go', null, null);
});

it('starts a request from a Slack sender without an account under their unverified name', function (): void {
    [, $task] = threadWithTask();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn');
    $request = PendingSteeringMessage::queueFor($task, 'Can you also fix the label?', 'slack', authorName: 'Sam Example');

    $run = app(ThreadTurns::class)->startRequest($task, $request->id);

    $prompt = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->sole();
    expect($run->prompt)->toBe("[Yak: request from Sam Example, a name from Slack that Yak has not verified]\n\nCan you also fix the label?")
        ->and($run->driver_user_id)->toBeNull()
        ->and($prompt->author_user_id)->toBeNull()
        ->and($prompt->author_name)->toBe('Sam Example')
        ->and($prompt->source)->toBe('slack');
});

it('makes the first driver the owner of a thread and keeps that owner', function (): void {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'steer');
    [$first, $other] = User::factory()->count(2)->create()->all();
    [$driven, $drivenTask] = threadWithTask();
    [$owned, $ownedTask] = threadWithTask();
    [$steered] = threadWithTask();
    $owned->forceFill(['owner_user_id' => $first->id])->save();

    app(ThreadTurns::class)->start($drivenTask, 'x', $first, null);
    app(ThreadTurns::class)->start($ownedTask, 'x', $other, null);
    app(ThreadTurns::class)->steer($steered, 'hello', $first, null);
    app(ThreadTurns::class)->steer($steered, 'again', $other, null);

    expect($driven->refresh()->owner_user_id)->toBe($first->id)
        ->and($owned->refresh()->owner_user_id)->toBe($first->id)
        ->and($steered->refresh()->owner_user_id)->toBe($first->id);
});

/** @return array{0: Thread, 1: YakTask} a thread without an account, resolved by the real resolver */
function threadTurnsWithoutAccount(): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->byDefault();
    app()->forgetInstance(ClaudeAccountResolver::class);
    app()->offsetUnset(ClaudeAccountResolver::class);

    $thread = Thread::factory()->create(['claude_account_id' => null, 'repo' => 'acme/web']);

    return [$thread, YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/web'])];
}

it('runs on the shared account of the repository when the driver has none', function (): void {
    [$thread, $task] = threadTurnsWithoutAccount();
    ClaudeAccount::factory()->system()->default()->create();
    $unattended = ClaudeAccount::factory()->system()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/web', 'work' => ClaudeAccountWork::Observations, 'claude_account_id' => $unattended->id]);

    $run = app(ThreadTurns::class)->start($task, 'go', User::factory()->create(), null);

    expect($run->claude_account_id)->toBe($unattended->id)
        ->and($thread->refresh()->claude_account_id)->toBe($unattended->id);
});

it('runs on the global system account when nothing else is usable', function (): void {
    [, $task] = threadTurnsWithoutAccount();
    $system = ClaudeAccount::factory()->system()->default()->create();

    expect(app(ThreadTurns::class)->start($task, 'go', null, null)->claude_account_id)->toBe($system->id);
});

it('throws a failure that jobs recognize when no account is usable', function (): void {
    [, $task] = threadTurnsWithoutAccount();
    $detector = new class
    {
        use ReportsMissingAccount;

        public function check(Throwable $exception): bool
        {
            return $this->isMissingAccountFailure($exception);
        }
    };

    expect(fn () => app(ThreadTurns::class)->start($task, 'go', null, null))
        ->toThrow(fn (RuntimeException $exception) => expect($detector->check($exception))->toBeTrue())
        ->and($detector->check(new RuntimeException('Something else')))->toBeFalse()
        ->and($detector->check(new LogicException('No usable Claude account for thread 1.')))->toBeFalse();
});

it('refuses a message once the repository of a thread with private access became public', function (): void {
    [$thread, $task] = threadWithTask();
    Repository::factory()->public()->create(['slug' => $thread->repo]);
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldNotReceive('startRunner', 'turn');

    expect(fn () => app(ThreadTurns::class)->start($task, 'go', null, null))->toThrow(ThreadActionRefused::class)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->exists())->toBeFalse();
});

it('does not send an answer to a held step for a person who may no longer answer it', function (): void {
    [$thread, $task] = threadWithTask();
    Repository::factory()->create(['slug' => $thread->repo]);
    $uuid = (string) Str::uuid();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => $uuid]);
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldNotReceive('startRunner', 'turn');

    expect(fn () => app(ThreadTurns::class)->start($task, 'Go on.', User::factory()->create(), null, answerUuid: $uuid))->toThrow(HeldStepWaits::class)
        ->and($hold->refresh()->answer)->toBeNull();
});
