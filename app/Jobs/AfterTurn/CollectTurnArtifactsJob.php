<?php

namespace App\Jobs\AfterTurn;

use App\Enums\ThreadSandboxState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\TurnFiles;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Copies the files of a turn on another server that no {@see FinishThreadTurnJob} copies them for, such as a stopped turn.
 * It waits a day for a server that does not answer; the files of a sandbox that was given up meanwhile are gone.
 */
class CollectTurnArtifactsJob implements ShouldQueue
{
    use Queueable;

    private const int RETRY_SECONDS = 60;

    private const string HOLDER = 'collect-turn-artifacts';

    public int $timeout = 600;

    public int $maxExceptions = 3;

    public function __construct(public readonly int $taskRunId)
    {
        $this->onQueue('yak-claude');
    }

    /** Also keeps the sandbox awake until a worker takes the job. */
    public static function queueFor(Thread $thread, TaskRun $run): void
    {
        app(ThreadSandbox::class)->holdAwake($thread, 600, self::HOLDER);
        self::dispatch($run->id);
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(ThreadSandbox $sandbox, TurnFiles $files, ChildOutcomeRecorder $outcomes): void
    {
        $run = TaskRun::query()->with('thread')->find($this->taskRunId);
        $thread = $run?->thread;

        if ($run === null || $thread === null) {
            return;
        }

        $wasAsleep = in_array($thread->sandbox_state, [ThreadSandboxState::Paused, ThreadSandboxState::Stopped], true);
        $sandbox->holdAwake($thread, $this->timeout, self::HOLDER);

        try {
            $isCollected = $files->collect($thread, $run);

            if (! $isCollected) {
                $this->release(self::RETRY_SECONDS);
            }
        } finally {
            $sandbox->releaseHold($thread, self::HOLDER);

            // One that was awake stays so for a reply, as after every turn.
            if ($wasAsleep) {
                rescue(fn () => $sandbox->pauseIfIdle($thread->refresh()));
            }
        }

        // The job that finished the turn of this sub-thread left the sandbox only for its files. After a newer turn the
        // sandbox holds the files of that one, and its own end removes it.
        if ($isCollected && $run->completion_dispatched_at !== null && $run->task?->thread_id === $thread->id
            && TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->doesntExist()) {
            rescue(fn () => $outcomes->removeSandboxAfterTurn($thread->refresh(), $run, $run->task));
        }
    }
}
