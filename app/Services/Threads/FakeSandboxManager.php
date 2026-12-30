<?php

namespace App\Services\Threads;

use App\Enums\ThreadSandboxState;
use App\Exceptions\InvalidSandboxTransition;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * In-memory sandbox manager with the real state machine. It never touches the
 * database; a thread's row seeds its state the first time the fake sees it.
 */
class FakeSandboxManager implements SandboxManager
{
    /** @var list<array{operation: string, threadId: int, arguments: array<string, mixed>}> */
    public array $calls = [];

    public int $memoryBytes = 32 * 1024 ** 3;

    public int $totalMemoryBytes = 64 * 1024 ** 3;

    public float $cpuRatio = 0.25;

    public int $cores = 8;

    public float $poolPercent = 10.0;

    private bool $copyShouldFail = false;

    /** @var array<int, true> */
    private array $leftRunning = [];

    /** @var array<int, true> */
    private array $lost = [];

    /** @var array<int, ThreadSandboxState> */
    private array $states = [];

    /** @var list<ProcessResult|Throwable> */
    private array $execResults = [];

    /** Makes the next copyFrom throw, as a failed `incus copy` does. */
    public function failNextCopy(): void
    {
        $this->copyShouldFail = true;
    }

    /** The container runs although the thread's row says stopped, as after a start that ended half way. */
    public function leaveRunning(Thread $thread): void
    {
        $this->states[$thread->id] = ThreadSandboxState::Running;
        $this->leftRunning[$thread->id] = true;
    }

    /** The container is gone although the thread's row says otherwise, as after a removal that was cut off. */
    public function loseContainer(Thread $thread): void
    {
        $this->states[$thread->id] = ThreadSandboxState::Destroyed;
        $this->lost[$thread->id] = true;
    }

    public function queueExecResult(ProcessResult|Throwable $result): void
    {
        $this->execResults[] = $result;
    }

    public function create(Thread $thread): void
    {
        $this->move($thread, 'create', [ThreadSandboxState::None, ThreadSandboxState::Destroyed], ThreadSandboxState::Stopped);
    }

    public function start(Thread $thread): void
    {
        if (isset($this->leftRunning[$thread->id])) {
            unset($this->leftRunning[$thread->id]);

            throw SandboxCommandFailed::for('start', Process::result(errorOutput: 'Error: The instance is already running', exitCode: 1));
        }

        $this->move($thread, 'start', [ThreadSandboxState::Stopped], ThreadSandboxState::Running);
    }

    public function pause(Thread $thread): void
    {
        $this->move($thread, 'pause', [ThreadSandboxState::Running], ThreadSandboxState::Paused);
    }

    public function resume(Thread $thread): void
    {
        $this->move($thread, 'resume', [ThreadSandboxState::Paused], ThreadSandboxState::Running);
    }

    public function stop(Thread $thread, int $timeoutSeconds): void
    {
        $this->move($thread, 'stop', [ThreadSandboxState::Running, ThreadSandboxState::Paused], ThreadSandboxState::Stopped, ['timeoutSeconds' => $timeoutSeconds]);
    }

    public function pushRecorder(Thread $thread): void
    {
        $this->calls[] = ['operation' => 'pushRecorder', 'threadId' => $thread->id, 'arguments' => []];
    }

    public function setMemoryLimit(Thread $thread, string $limit): void
    {
        $this->calls[] = ['operation' => 'setMemoryLimit', 'threadId' => $thread->id, 'arguments' => ['limit' => $limit]];
    }

    public function destroy(Thread $thread): void
    {
        // Incus answers "not found" for a container that is gone, which counts as deleted.
        $lost = isset($this->lost[$thread->id]) ? [ThreadSandboxState::Destroyed] : [];
        unset($this->lost[$thread->id]);

        $this->move($thread, 'destroy', [ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped, ...$lost], ThreadSandboxState::Destroyed);
    }

    public function exec(Thread $thread, array $command, #[\SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        $state = $this->state($thread);

        if (! in_array($state, [ThreadSandboxState::Running, ThreadSandboxState::Paused], true)) {
            throw InvalidSandboxTransition::for('exec in', $state);
        }

        $this->calls[] = ['operation' => 'exec', 'threadId' => $thread->id, 'arguments' => ['command' => $command, 'stdin' => $stdin, 'env' => $env, 'timeout' => $timeout]];

        $queued = array_shift($this->execResults);

        if ($queued instanceof Throwable) {
            throw $queued;
        }

        // A script that prints markers carrying a value made for its call is answered as a shell would answer it.
        if ($queued instanceof ProcessResult && $stdin !== null && preg_match('/@@YAK([0-9a-f]{32})_/', $stdin, $token) === 1) {
            $queued = Process::result(str_replace('@@YAK_', "@@YAK{$token[1]}_", $queued->output()), $queued->errorOutput(), (int) $queued->exitCode());
        }

        return $queued
            ?? ($command === SandboxAddress::COMMAND ? Process::result("2: eth0    inet 10.100.0.2/24 scope global eth0\n") : Process::result());
    }

    public function copyFrom(Thread $source, Thread $target): void
    {
        if ($this->copyShouldFail) {
            $this->copyShouldFail = false;

            throw SandboxCommandFailed::for('copy', Process::result(errorOutput: 'copy failed', exitCode: 1));
        }

        $sourceState = $this->state($source);

        if ($sourceState === ThreadSandboxState::None || $sourceState === ThreadSandboxState::Destroyed) {
            throw InvalidSandboxTransition::for('copy', $sourceState);
        }

        $this->move($target, 'copyFrom', [ThreadSandboxState::None, ThreadSandboxState::Destroyed], ThreadSandboxState::Stopped, ['sourceThreadId' => $source->id]);
    }

    public function state(Thread $thread): ThreadSandboxState
    {
        return $this->states[$thread->id] ??= $thread->sandbox_state;
    }

    public function reconcile(Thread $thread): ThreadSandboxState
    {
        return $this->state($thread);
    }

    public function availableMemoryBytes(): int
    {
        return $this->memoryBytes;
    }

    public function totalMemoryBytes(): int
    {
        return $this->totalMemoryBytes;
    }

    public function cpuUsedRatio(): float
    {
        return $this->cpuRatio;
    }

    public function cpuCores(): int
    {
        return $this->cores;
    }

    public function poolUsedPercent(): float
    {
        return $this->poolPercent;
    }

    /**
     * @param  list<ThreadSandboxState>  $allowedFrom
     * @param  array<string, mixed>  $arguments
     */
    private function move(Thread $thread, string $operation, array $allowedFrom, ThreadSandboxState $to, array $arguments = []): void
    {
        $from = $this->state($thread);

        if (! in_array($from, $allowedFrom, true)) {
            throw InvalidSandboxTransition::for($operation, $from);
        }

        $this->states[$thread->id] = $to;
        $this->calls[] = ['operation' => $operation, 'threadId' => $thread->id, 'arguments' => $arguments];
    }
}
