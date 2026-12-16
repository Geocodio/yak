<?php

namespace App\Console\Commands;

use App\Enums\ThreadState;
use App\Enums\ThreadStatus;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Thread;
use App\Models\ThreadViewerState;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('threads:record-dust')]
#[Description('Re-checks quiet open threads whose last activity is old enough to collect dust')]
class RecordThreadDust extends Command
{
    /** The shortest dust threshold a person can set; threads quieter than this cannot be dusty for anyone yet. */
    private const QUIET_DAYS = 3;

    public function handle(): int
    {
        $quietStates = [ThreadState::YourTurn, ThreadState::Working, ThreadState::ChecksRunning, ThreadState::WaitingOnOthers];
        $cutoff = now()->subDays(self::QUIET_DAYS);

        Thread::query()->withoutGlobalScopes()
            ->whereNull('parent_thread_id')
            ->where('status', ThreadStatus::Open)
            ->whereIn('id', ThreadViewerState::query()->select('thread_id')->where('is_dusty', false)->whereIn('state', array_map(fn (ThreadState $state): string => $state->value, $quietStates)))
            ->whereRaw('coalesce(last_activity_at, created_at) < ?', [$cutoff])
            ->where(fn ($query) => $query->whereNull('last_pull_request_event_at')->orWhere('last_pull_request_event_at', '<', $cutoff))
            ->pluck('id')
            ->each(fn (int $id) => RecordThreadStatesJob::dispatch($id));

        return self::SUCCESS;
    }
}
