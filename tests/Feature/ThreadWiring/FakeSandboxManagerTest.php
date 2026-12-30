<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\InvalidSandboxTransition;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Support\Facades\Process;

/** The fake only reads the id and the recorded state, so the thread is not saved. */
function wiringSandboxThread(int $id, ThreadSandboxState $state = ThreadSandboxState::None): Thread
{
    return (new Thread)->forceFill(['id' => $id, 'sandbox_state' => $state]);
}

it('walks the lifecycle of a sandbox, records each call and copies only an existing one', function (): void {
    $sandboxes = app(SandboxManager::class);
    $thread = wiringSandboxThread(1);

    expect($sandboxes)->toBeInstanceOf(FakeSandboxManager::class)
        ->and($sandboxes->state($thread))->toBe(ThreadSandboxState::None);

    $steps = [
        'create' => ThreadSandboxState::Stopped,
        'start' => ThreadSandboxState::Running,
        'pause' => ThreadSandboxState::Paused,
        'resume' => ThreadSandboxState::Running,
        'stop' => ThreadSandboxState::Stopped,
        'destroy' => ThreadSandboxState::Destroyed,
    ];

    foreach ($steps as $operation => $state) {
        $operation === 'stop' ? $sandboxes->stop($thread, 60) : $sandboxes->{$operation}($thread);
        expect($sandboxes->state($thread))->toBe($state, $operation);
    }

    expect(array_column($sandboxes->calls, 'operation'))->toBe(array_keys($steps))
        ->and($sandboxes->calls[4]['arguments'])->toBe(['timeoutSeconds' => 60]);

    $target = wiringSandboxThread(2);
    expect(fn () => $sandboxes->copyFrom($thread, $target))->toThrow(InvalidSandboxTransition::class);

    $sandboxes->create($thread);
    $sandboxes->copyFrom($thread, $target);
    $sandboxes->start($target);
    $sandboxes->pause($target);
    $sandboxes->stop($target, 30);

    expect($sandboxes->state($target))->toBe(ThreadSandboxState::Stopped)
        ->and($sandboxes->state($thread))->toBe(ThreadSandboxState::Stopped);

    $sandboxes->memoryBytes = 4 * 1024 ** 3;
    $sandboxes->poolPercent = 85.5;

    expect($sandboxes->availableMemoryBytes())->toBe(4 * 1024 ** 3)
        ->and($sandboxes->poolUsedPercent())->toBe(85.5);
});

it('throws on a transition the state machine does not allow and records nothing', function (): void {
    $sandboxes = new FakeSandboxManager;
    $disallowed = [
        'create' => [ThreadSandboxState::Running, ThreadSandboxState::Stopped],
        'start' => [ThreadSandboxState::None, ThreadSandboxState::Running, ThreadSandboxState::Destroyed],
        'pause' => [ThreadSandboxState::Stopped, ThreadSandboxState::Paused],
        'resume' => [ThreadSandboxState::Running, ThreadSandboxState::Stopped],
        'stop' => [ThreadSandboxState::None, ThreadSandboxState::Stopped],
        'destroy' => [ThreadSandboxState::None, ThreadSandboxState::Destroyed],
    ];
    $id = 0;

    foreach ($disallowed as $operation => $states) {
        foreach ($states as $from) {
            $thread = wiringSandboxThread(++$id, $from);
            $case = "{$operation} from {$from->value}";

            expect(fn () => $operation === 'stop' ? $sandboxes->stop($thread, 1) : $sandboxes->{$operation}($thread))->toThrow(InvalidSandboxTransition::class)
                ->and($sandboxes->state($thread))->toBe($from, $case);
        }
    }

    expect($sandboxes->calls)->toBe([]);
});

it('runs commands only in an awake sandbox and returns the queued results first', function (): void {
    $sandboxes = new FakeSandboxManager;
    $thread = wiringSandboxThread(1, ThreadSandboxState::Stopped);

    expect(fn () => $sandboxes->exec($thread, ['ls']))->toThrow(InvalidSandboxTransition::class);

    $sandboxes->start($thread);
    $sandboxes->queueExecResult(Process::result(output: 'queued', exitCode: 3));
    $first = $sandboxes->exec($thread, ['git', 'status'], 'input', ['A' => 'b']);
    $second = $sandboxes->exec($thread, ['true']);

    expect(trim($first->output()))->toBe('queued')
        ->and($first->exitCode())->toBe(3)
        ->and($second->successful())->toBeTrue()
        ->and($sandboxes->calls[1]['operation'])->toBe('exec')
        ->and($sandboxes->calls[1]['arguments'])->toBe(['command' => ['git', 'status'], 'stdin' => 'input', 'env' => ['A' => 'b'], 'timeout' => null]);

    $paused = wiringSandboxThread(2, ThreadSandboxState::Paused);
    $sandboxes->resume($paused);
    expect($sandboxes->state($paused))->toBe(ThreadSandboxState::Running);
});
