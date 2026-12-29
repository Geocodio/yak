<?php

namespace App\Console\Commands;

use App\Enums\RestoreStepStatus;
use App\Enums\ThreadKind;
use App\Enums\TurnState;
use App\Exceptions\TurnStuck;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRestoreStep;
use App\Services\Threads\Preview\ThreadPreviewRestore;
use App\Services\Threads\ThreadTurns;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The alarm for a message that Claude does not start on. It runs from the scheduler, so it also works when the
 * thread driver is the part that is stuck. A thread that is blocked or whose sandbox is
 * being built is not reported: its page says what it waits for.
 */
#[Signature('yak:report-stuck-turns')]
#[Description('Report turns that Claude has not started on and that wait for no known reason')]
class ReportStuckTurnsCommand extends Command
{
    private const int STUCK_AFTER_MINUTES = 3;

    public function handle(): int
    {
        $turns = TaskRun::query()
            ->whereNotNull('thread_id')
            ->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)
            ->whereNull('agent_started_at')
            ->where('created_at', '<=', now()->subMinutes(self::STUCK_AFTER_MINUTES))
            ->get();

        $readyThreadIds = Thread::query()->withoutGlobalScopes()
            ->whereKey($turns->pluck('thread_id')->unique())
            ->unblocked()
            ->whereDoesntHave('restoreSteps', $this->isRunning(...))
            // A research sub-thread works in the sandbox of its parent.
            ->whereNot(fn (Builder $research) => $research
                ->where('kind', ThreadKind::Research)
                ->whereHas('parent', fn (Builder $parent) => $parent->withoutGlobalScopes()->whereHas('restoreSteps', $this->isRunning(...))))
            ->pluck('id');

        foreach ($turns as $run) {
            $waitKey = "stuck-turn-waits:{$run->id}";

            // The minutes count from the last time the turn was seen waiting for a known reason.
            if (! in_array($run->turn_state, [TurnState::Pending, TurnState::Running], true) || ! $readyThreadIds->contains($run->thread_id)) {
                Cache::put($waitKey, true, now()->addMinutes(self::STUCK_AFTER_MINUTES));
            } elseif (! Cache::has($waitKey) && Cache::add("stuck-turn-reported:{$run->id}", true, now()->addDay())) {
                report(new TurnStuck("Claude has not started on turn {$run->id} of thread {$run->thread_id} after " . self::STUCK_AFTER_MINUTES . ' minutes.'));
            }
        }

        return self::SUCCESS;
    }

    /**
     * A step that began too long ago hangs or belongs to a job that died, so it no longer explains the wait.
     *
     * @param  Builder<ThreadRestoreStep>  $steps
     */
    private function isRunning(Builder $steps): void
    {
        $steps->where('status', RestoreStepStatus::Running)->where('started_at', '>=', now()->subSeconds(ThreadPreviewRestore::RUNNING_STEP_SECONDS));
    }
}
