<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\TurnState;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\AfterTurn\CollectTurnArtifactsJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Projects\ProjectFiles;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Copies the conversation and the files of a turn that ended on another server, once. The job that finishes the turn does
 * it before it uses or deletes the sandbox; a turn without such a job has {@see CollectTurnArtifactsJob}.
 * On the main server {@see TurnFinisher} copies them itself.
 */
class TurnFiles
{
    public function __construct(
        private readonly SandboxServers $servers,
        private readonly ThreadSandbox $sandbox,
        private readonly SessionFileSync $sessions,
        private readonly ThreadArtifacts $artifacts,
        private readonly WalkthroughTurn $walkthrough,
    ) {}

    /** Names the copy of the turn, also for its second try after a failure ({@see SandboxServers::deservesSecondTry()}). */
    public static function key(TaskRun $run): string
    {
        return "turn-files:{$run->id}";
    }

    /** False when the server or the sandbox is not there yet, so the caller tries again later. Never throws. */
    public function collect(Thread $thread, TaskRun $run): bool
    {
        $server = $thread->sandboxServer();
        $key = self::key($run);

        // The files went with a sandbox that is gone or is being replaced.
        if ($server === SandboxReference::LOCAL || Cache::has($key) || $thread->isWithoutSandbox() || $thread->hasUnfinishedRestore()) {
            return true;
        }

        try {
            if (! $this->servers->isReachable($server)) {
                // The failure before was the server going away, so the copy gets another try when it is back.
                $this->servers->endSecondTry($key);

                return false;
            }

            if ($this->isLeftToNewerTurn($thread, $run)) {
                $this->finish($thread, $run, $key);

                return true;
            }

            // The sandbox may have been paused meanwhile, or stopped when its server started again.
            if (! $this->sandbox->ensureAwake($thread)->ready) {
                return false;
            }

            rescue(fn () => $this->sessions->syncFromSandbox($thread));
            $this->artifacts->collect($thread, $run);
            rescue(fn () => app(ProjectFiles::class)->followThread($thread));
        } catch (SandboxServerUnreachable) {
            $this->servers->endSecondTry($key);

            return false;
        } catch (Throwable $exception) {
            report($exception);

            if ($this->servers->deservesSecondTry($server, $key)) {
                return false;
            }
        }

        $this->finish($thread, $run, $key);

        return true;
    }

    /**
     * A turn that started meanwhile writes in the same folder, and its own end copies what is there. Only the parts of a
     * recording depend on the turn that made them.
     */
    private function isLeftToNewerTurn(Thread $thread, TaskRun $run): bool
    {
        $newer = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->whereNotNull('agent_started_at')->latest('id')->first();

        return $newer !== null && (! $this->walkthrough->isRecordingTurn($run) || $this->walkthrough->isRecordingTurn($newer));
    }

    private function finish(Thread $thread, TaskRun $run, string $key): void
    {
        if (Cache::add($key, true, now()->addDay()) && $run->turn_state === TurnState::Completed) {
            rescue(fn () => $this->artifacts->openPullRequestIfRequested($thread, $run));
        }
    }
}
