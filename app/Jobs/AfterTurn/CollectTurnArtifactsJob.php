<?php

namespace App\Jobs\AfterTurn;

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Projects\ProjectFiles;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadSandbox;
use App\Services\Walkthroughs\WalkthroughTurn;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Copies the conversation and the files of a turn that ended on another server. It waits a day for a server that does not
 * answer; the files of a sandbox that was given up meanwhile are gone.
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

    public function handle(SandboxServers $servers, ThreadSandbox $sandbox, SessionFileSync $sessions, ThreadArtifacts $artifacts, ProjectFiles $projectFiles, WalkthroughTurn $walkthrough): void
    {
        $run = TaskRun::query()->with('thread')->find($this->taskRunId);
        $thread = $run?->thread;

        if ($run === null || $thread === null || $thread->isWithoutSandbox()) {
            return;
        }

        if (! $servers->isReachable($thread->sandboxServer())) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        // The files went with the sandbox that is being replaced.
        if ($thread->hasUnfinishedRestore()) {
            return;
        }

        $sandbox->holdAwake($thread, $this->timeout, self::HOLDER);

        try {
            // The sandbox may have been paused meanwhile, or stopped when its server started again.
            if (! $sandbox->ensureAwake($thread)->ready) {
                $this->release(self::RETRY_SECONDS);

                return;
            }

            $newer = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->whereNotNull('agent_started_at')->latest('id')->first();

            // A turn that started meanwhile writes in the same folder, and its own end copies what is there. Only the
            // parts of a recording depend on the turn that made them.
            if ($newer === null || ($walkthrough->isRecordingTurn($run) && ! $walkthrough->isRecordingTurn($newer))) {
                rescue(fn () => $sessions->syncFromSandbox($thread));
                $artifacts->collect($thread, $run);
                rescue(fn () => $projectFiles->followThread($thread));
            }
        } finally {
            $sandbox->releaseHold($thread, self::HOLDER);
            rescue(fn () => $sandbox->pauseIfIdle($thread->refresh()));
        }

        if ($run->turn_state === TurnState::Completed) {
            $artifacts->openPullRequestIfRequested($thread, $run);
        }
    }
}
