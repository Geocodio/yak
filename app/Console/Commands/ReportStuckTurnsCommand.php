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

    /** Turn id => when this check first saw it wait for no known reason. */
    private const string WAITING_SINCE_KEY = 'stuck-turns:waiting-since';

    public function handle(): int
    {
        $seenBefore = Cache::get(self::WAITING_SINCE_KEY, []);
        $now = now()->getTimestamp();

        $waiting = TaskRun::query()
            ->whereIn('turn_state', [TurnState::Pending, TurnState::Running])
            ->whereNull('agent_started_at')
            ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->unblocked()
                ->whereDoesntHave('restoreSteps', $this->isRunning(...))
                // A research sub-thread works in the sandbox of its parent.
                ->whereNot(fn (Builder $research) => $research
                    ->where('kind', ThreadKind::Research)
                    ->whereHas('parent', fn (Builder $parent) => $parent->withoutGlobalScopes()->whereHas('restoreSteps', $this->isRunning(...))))
                ->select('id'))
            ->get();

        // A turn that is blocked, started or whose sandbox is being built drops out, so the time it waited for a known reason never counts.
        // A turn that a rebuild puts back to its start counts from there.
        $waitingSince = $waiting->mapWithKeys(fn (TaskRun $run): array => [$run->id => max($seenBefore[$run->id] ?? $now, $run->started_at->getTimestamp())])->all();
        Cache::put(self::WAITING_SINCE_KEY, $waitingSince, now()->addHour());

        $waiting
            ->filter(fn (TaskRun $run): bool => $now - $waitingSince[$run->id] >= self::STUCK_AFTER_MINUTES * 60)
            ->filter(fn (TaskRun $run): bool => Cache::add("stuck-turn-reported:{$run->id}", true, now()->addDay()))
            ->each(fn (TaskRun $run) => report(new TurnStuck("Claude has not started on turn {$run->id} of thread {$run->thread_id} after " . self::STUCK_AFTER_MINUTES . ' minutes.')));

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
