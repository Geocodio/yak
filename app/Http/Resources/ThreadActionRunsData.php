<?php

namespace App\Http\Resources;

use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;

/**
 * The `actionRuns` prop of `Threads/Show`: the latest run of each action started on the thread, by kind. A pending
 * run shows while it works, a failed one until the person tries again or a day passes, a finished one for a few
 * minutes so the page can say what happened. A thread deletion runs on the person who started it, because the thread
 * is gone when it ends; its kind carries the thread's public id.
 */
final class ThreadActionRunsData
{
    private const FAILED_SHOWN_HOURS = 24;

    private const DONE_SHOWN_MINUTES = 5;

    public static function deleteKind(Thread $thread): string
    {
        return "thread.delete.{$thread->public_id}";
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function for(Thread $thread, ?User $viewer): array
    {
        $runs = ActionRun::query()
            ->where('created_at', '>=', now()->subHours(self::FAILED_SHOWN_HOURS))
            ->where(function ($query) use ($thread, $viewer): void {
                $query->where(fn ($onThread) => $onThread->where('subject_type', $thread->getMorphClass())->where('subject_id', $thread->id));

                if ($viewer !== null) {
                    $query->orWhere(fn ($onViewer) => $onViewer
                        ->where('subject_type', $viewer->getMorphClass())
                        ->where('subject_id', $viewer->id)
                        ->where('kind', self::deleteKind($thread)));
                }
            })
            ->orderBy('id')
            ->get()
            ->keyBy('kind');

        return $runs
            ->filter(fn (ActionRun $run): bool => match ($run->status) {
                'pending' => true,
                'failed' => true,
                default => $run->finished_at !== null && $run->finished_at->gte(now()->subMinutes(self::DONE_SHOWN_MINUTES)),
            })
            ->map(fn (ActionRun $run): array => ActionRunData::for($run))
            ->all();
    }
}
