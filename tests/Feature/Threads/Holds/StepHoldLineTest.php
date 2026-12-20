<?php

use App\Enums\StepHoldKind;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadDriver;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

/**
 * @param  array<string, mixed>  $overrides
 */
function pushHeldLine(Thread $thread, int $sequence, array $overrides = [], int $generation = 1): void
{
    $line = ['type' => 'runner', 'event' => 'held', 'toolUseId' => 'toolu_1', 'toolName' => 'Bash', 'input' => ['command' => 'npm publish', 'description' => 'Publish the package'], 'reasonType' => 'classifier', 'reason' => 'Publishes to a registry', 'approvable' => null, 'agentId' => null, ...$overrides];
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

it('maps the reason type to a kind', function (?string $reasonType, ?bool $approvable, StepHoldKind $kind) {
    [$thread] = runningTurnFor();

    pushHeldLine($thread, 1, ['reasonType' => $reasonType, 'approvable' => $approvable]);

    expect(StepHold::query()->sole()->kind)->toBe($kind);
})->with([
    'classifier' => ['classifier', null, StepHoldKind::Held],
    'safety check' => ['safetyCheck', true, StepHoldKind::SafetyCheck],
    'safety check not approvable' => ['safetyCheck', false, StepHoldKind::Blocked],
    'rule' => ['rule', false, StepHoldKind::Blocked],
]);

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
