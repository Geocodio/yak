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
        $quietStates = array_values(array_filter(ThreadState::cases(), fn (ThreadState $state): bool => $state->canCollectDust()));
        $cutoff = now()->subDays(self::QUIET_DAYS);

        Thread::query()->withoutGlobalScopes()
            ->whereNull('parent_thread_id')
            ->where('status', ThreadStatus::Open)
            ->whereRaw('coalesce(last_activity_at, created_at) < ?', [$cutoff])
            ->where(fn ($query) => $query->whereNull('last_pull_request_event_at')->orWhere('last_pull_request_event_at', '<', $cutoff))
            ->get(['id', 'last_activity_at', 'created_at', 'last_pull_request_event_at'])
            ->filter(fn (Thread $thread): bool => $this->isDueForSomeone($thread, $quietStates))
            ->each(fn (Thread $thread) => RecordThreadStatesJob::dispatch($thread->id));

        return self::SUCCESS;
    }

    /**
     * Whether a person on record has a dust threshold the thread's quiet time has reached but is not marked dusty yet,
     * so a person with dust off or a long threshold does not re-queue the thread every hour.
     *
     * @param  list<ThreadState>  $quietStates
     */
    private function isDueForSomeone(Thread $thread, array $quietStates): bool
    {
        $activityAt = $thread->last_activity_at ?? $thread->created_at;
        $lastAt = $thread->last_pull_request_event_at !== null && ($activityAt === null || $thread->last_pull_request_event_at->greaterThan($activityAt)) ? $thread->last_pull_request_event_at : $activityAt;

        if ($lastAt === null) {
            return false;
        }

        $idleDays = (int) floor($lastAt->diffInDays(now(), true));

        return ThreadViewerState::query()
            ->where('thread_id', $thread->id)
            ->where('is_dusty', false)
            ->whereIn('state', array_map(fn (ThreadState $state): string => $state->value, $quietStates))
            ->whereHas('user', fn ($users) => $users->where('dust_after_days', '>', 0)->where('dust_after_days', '<=', $idleDays))
            ->exists();
    }
}
