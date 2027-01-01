<?php

namespace App\Http\Resources;

use App\Jobs\Threads\RebuildElsewhereJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
     * Where a request for a thread that was just deleted goes: the home page, with what the delete run reported. Null
     * for any other missing page, so those still answer 404.
     */
    public static function redirectAfterDelete(Request $request): ?RedirectResponse
    {
        $user = $request->user();
        $publicId = $request->route('thread');

        if ($user === null || $request->route()?->getName() !== 'threads.show' || ! is_string($publicId)) {
            return null;
        }

        $run = ActionRun::query()
            ->where('subject_type', $user->getMorphClass())
            ->where('subject_id', $user->id)
            ->where('kind', "thread.delete.{$publicId}")
            ->where('status', 'done')
            ->latest('id')
            ->first();

        return $run === null ? null : redirect()->route('home')->with('success', 'The thread was deleted.');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function for(Thread $thread, ?User $viewer): array
    {
        // The sandbox of a research sub-thread is that of its parent, and so is the rebuild of it.
        $holderId = $thread->isResearchChild() ? $thread->parent_thread_id : null;

        $runs = ActionRun::query()
            ->where('created_at', '>=', now()->subHours(self::FAILED_SHOWN_HOURS))
            ->where(function ($query) use ($thread, $viewer, $holderId): void {
                $query->where(fn ($onThread) => $onThread->where('subject_type', $thread->getMorphClass())->where('subject_id', $thread->id));

                if ($holderId !== null) {
                    $query->orWhere(fn ($onHolder) => $onHolder
                        ->where('subject_type', $thread->getMorphClass())
                        ->where('subject_id', $holderId)
                        ->where('kind', RebuildElsewhereJob::KIND));
                }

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
