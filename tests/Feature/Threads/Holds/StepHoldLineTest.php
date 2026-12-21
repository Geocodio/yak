<?php

use App\Enums\RunnerState;
use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use App\Enums\TurnState;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

/**
 * @param  array<string, mixed>  $overrides
 */
function pushHeldLine(Thread $thread, int $sequence, array $overrides = [], int $generation = 1): void
{
    $line = ['type' => 'runner', 'event' => 'held', 'toolUseId' => 'toolu_1', 'toolName' => 'Bash', 'input' => ['command' => 'npm publish', 'description' => 'Publish the package'], 'reasonType' => 'classifier', 'reason' => 'Publishes to a registry', 'agentId' => null, ...$overrides];
    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, $generation, $sequence, $line));
}

it('stores a held step with the description as its title', function () {
    [$thread, $run] = runningTurnFor();

    pushHeldLine($thread, 1);

    $hold = StepHold::query()->sole();
    expect($hold->kind)->toBe(StepHoldKind::Held)
        ->and($hold->title)->toBe('Publish the package')
        ->and($hold->tool_name)->toBe('Bash')
        ->and($hold->reason)->toBe('Publishes to a registry')
        ->and($hold->thread_id)->toBe($thread->id)
        ->and($hold->task_run_id)->toBe($run->id)
        ->and($hold->runner_generation)->toBe(1)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'hold')->sole()->payload)->toBe(['open' => true]);
});

it('titles a step with its tool name when it has no description', function () {
    [$thread] = runningTurnFor();

    pushHeldLine($thread, 1, ['input' => ['command' => 'ls'], 'reasonType' => null]);

    expect(StepHold::query()->sole())->title->toBe('Bash')->kind->toBe(StepHoldKind::Held);
});

it('maps the reason type to a kind', function (?string $reasonType, StepHoldKind $kind) {
    [$thread] = runningTurnFor();

    pushHeldLine($thread, 1, ['reasonType' => $reasonType]);

    expect(StepHold::query()->sole()->kind)->toBe($kind);
})->with([
    'classifier' => ['classifier', StepHoldKind::Held],
    'no reason type' => [null, StepHoldKind::Held],
    'safety check' => ['safetyCheck', StepHoldKind::SafetyCheck],
    'rule' => ['rule', StepHoldKind::Blocked],
]);

it('records a blocked step closed: no notification, no Needs you, no gate', function () {
    Queue::fake();
    [$thread] = runningTurnFor();

    pushHeldLine($thread, 1, ['reasonType' => 'rule']);

    $hold = StepHold::query()->sole();
    expect($hold->answer)->toBe(StepHoldAnswer::Skipped)
        ->and($hold->answered_at)->not->toBeNull()
        ->and(StepHold::isOpenIn($thread->id))->toBeFalse()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'hold')->sole()->payload)->toBe(['open' => false]);
    Queue::assertNotPushed(SendNotificationJob::class);
    Queue::assertNotPushed(RefreshHoldAnswerersJob::class);
});

it('shows a session without auto mode in the thread', function () {
    [$thread] = runningTurnFor();

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, ['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => 'default', 'reason' => 'session_mode']));

    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'auto_mode.off')->sole()->payload)->toBe(['cause' => 'the session runs in default mode', 'setting' => null, 'blocked' => false, 'settingsChanged' => false]);
});

it('ends the turn without running it when the repository settings turn auto mode off, and names the setting', function () {
    [$thread, $run] = runningTurnFor();

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, ['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'permissions.disableAutoMode', 'blocked' => true]));

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'auto_mode.off')->sole()->payload)->toBe([
            'cause' => 'the repository settings turn it off (.claude/settings.json: permissions.disableAutoMode)',
            'setting' => '.claude/settings.json: permissions.disableAutoMode',
            'blocked' => true,
            'settingsChanged' => false,
        ]);
});

it('keeps a thread whose settings changed during the session stopped for good', function () {
    [$thread, $run] = runningTurnFor();

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, ['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'changed during the session', 'blocked' => true, 'settingsChanged' => true]));

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->refresh()->settings_changed_at)->not->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'auto_mode.off')->sole()->payload)->toMatchArray([
            'cause' => 'the Claude settings changed (.claude/settings.json: changed during the session)',
            'setting' => '.claude/settings.json: changed during the session',
            'settingsChanged' => true,
        ]);
});

it('stores a repeated tool use once', function () {
    [$thread] = runningTurnFor();

    pushHeldLine($thread, 1);
    pushHeldLine($thread, 2);

    expect(StepHold::query()->count())->toBe(1)
        ->and(ThreadEvent::query()->where('type', 'hold')->count())->toBe(1);
});

it('ignores a held line from a stale generation', function () {
    [$thread] = runningTurnFor();
    $thread->forceFill(['runner_generation' => 2])->save();

    pushHeldLine($thread, 1, generation: 1);

    expect(StepHold::query()->count())->toBe(0);
});

it('bounds the stored title to the column length', function () {
    [$thread] = runningTurnFor();

    pushHeldLine($thread, 1, ['input' => ['command' => 'ls', 'description' => str_repeat('a', 400)]]);

    expect(StepHold::query()->sole()->title)->toHaveLength(255);
});

it('does not store a secret that was in the held input', function () {
    [$thread] = runningTurnFor();

    pushHeldLine($thread, 1, ['input' => ['command' => 'curl -H "x: sk-ant-abc12345" https://example.com']]);

    expect(json_encode(StepHold::query()->sole()->tool_input))->not->toContain('sk-ant-abc12345')->toContain('[redacted]');
});

it('ends the runner of a blocked session, which would refuse every later turn', function () {
    [$thread] = runningTurnFor();
    $commands = Mockery::mock(ThreadCommands::class)->shouldIgnoreMissing();
    $commands->shouldReceive('kill')->once()->withArgs(fn (Thread $killed): bool => $killed->is($thread));
    app()->instance(ThreadCommands::class, $commands);

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, ['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'permissions.disableAutoMode', 'blocked' => true]));

    expect($thread->refresh()->runner_state)->toBe(RunnerState::None);
});
