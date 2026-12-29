<?php

namespace App\Console\Commands;

use App\Enums\TurnState;
use App\Exceptions\TurnStuck;
use App\Models\TaskRun;
use App\Models\Thread;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The alarm for a message that Claude does not start on. It runs from the scheduler, so it also works when the
 * thread driver is the part that is stuck. A blocked thread is not reported: its page says what it waits for.
 */
#[Signature('yak:report-stuck-turns')]
#[Description('Report turns that Claude has not started on and that wait for no known reason')]
class ReportStuckTurnsCommand extends Command
{
    private const int STUCK_AFTER_MINUTES = 3;

    public function handle(): int
    {
        TaskRun::query()
            ->whereIn('turn_state', [TurnState::Pending, TurnState::Running])
            ->whereNull('agent_started_at')
            // A turn that a rebuild puts back to its start counts from there.
            ->where('started_at', '<=', now()->subMinutes(self::STUCK_AFTER_MINUTES))
            ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->unblocked()->select('id'))
            ->get()
            ->filter(fn (TaskRun $run): bool => Cache::add("stuck-turn-reported:{$run->id}", true, now()->addDay()))
            ->each(fn (TaskRun $run) => report(new TurnStuck("Claude has not started on turn {$run->id} of thread {$run->thread_id} after " . self::STUCK_AFTER_MINUTES . ' minutes.')));

        return self::SUCCESS;
    }
}
