<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Pulls one shared file from the sandbox while Claude's turn is still running, so a new version reaches every open
 * page within seconds. Writes of the same file that arrive before the job runs collapse into one job. The turn-end
 * collection finds the same bytes and adds no version. After a shell command it only looks at files whose modification
 * time and size changed (`onlyIfChanged`), so a build script that rewrites a shared file reaches the page too.
 */
class CollectSharedFileJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Covers the id pass of up to 30 seconds and the sandbox transfer around it; the default worker timeout is 30. */
    public int $timeout = 90;

    public function __construct(
        public readonly int $threadId,
        public readonly int $taskRunId,
        public readonly string $name,
        public readonly bool $onlyIfChanged = false,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->threadId}:{$this->name}:" . ($this->onlyIfChanged ? 'changed' : 'always');
    }

    public function handle(ThreadArtifacts $artifacts): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $run = TaskRun::query()->find($this->taskRunId);

        if ($thread === null || $run === null || $run->turn_state !== TurnState::Running || $thread->status !== ThreadStatus::Open) {
            return;
        }

        $stamp = $this->onlyIfChanged ? $this->stampOf($thread) : null;

        if ($this->onlyIfChanged && ($stamp === null || $stamp === Cache::get($this->stampKey()))) {
            return;
        }

        try {
            $artifacts->collectShared($thread, [$this->name], $run, waitSeconds: 5);
        } catch (LockTimeoutException) {
            $this->release(3);

            return;
        }

        if ($stamp !== null) {
            Cache::put($this->stampKey(), $stamp, now()->addDay());
        }

        ThreadShowChanged::publish($thread->id);
    }

    /**
     * The file's modification time and size in the sandbox, one cheap command; null when the sandbox is not running or
     * the file is not there. The same stamp as the last collection means the shell left the file alone.
     */
    private function stampOf(Thread $thread): ?string
    {
        if ($thread->sandbox_state !== ThreadSandboxState::Running || blank($thread->sandbox_container)) {
            return null;
        }

        $path = ($thread->primaryRepository->sandbox_path ?? '/workspace') . "/.yak-artifacts/shared/{$this->name}";

        try {
            $result = app(SandboxManager::class)->exec($thread, ['bash', '-lc', 'stat -c "%Y %s" ' . escapeshellarg($path)], timeout: 15);
        } catch (Throwable) {
            return null;
        }

        return $result->successful() && trim($result->output()) !== '' ? trim($result->output()) : null;
    }

    private function stampKey(): string
    {
        return "shared-file-stamp:{$this->threadId}:{$this->name}";
    }
}
