<?php

namespace App\Http\Resources;

use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The setup runs of the viewer that have not drawn an automation yet: still working, waiting for a sandbox, or stopped.
 * The array shape is the source of truth for `SetupRun` in `resources/js/types/automations.ts`.
 *
 * @phpstan-type SetupRun array{threadId: string, state: 'drawing'|'waiting'|'failed', startedAt: string, step: string|null}
 */
final class AutomationSetupRunData
{
    public const int SHOWN = 3;

    /**
     * @return list<SetupRun>
     */
    public static function for(User $viewer): array
    {
        /** @var Collection<int, Thread> $threads */
        $threads = Thread::query()->where('is_automation_setup', true)->where('owner_user_id', $viewer->id)->where('created_at', '>', now()->subDay())->orderByDesc('id')->limit(10)->get();
        $drawn = Automation::query()->whereIn('thread_id', $threads->pluck('id')->all())->pluck('thread_id')->all();

        $runs = [];

        foreach ($threads->reject(fn (Thread $thread): bool => in_array($thread->id, $drawn, true))->take(self::SHOWN) as $thread) {
            $state = match (true) {
                $thread->status === ThreadStatus::Closed => 'failed',
                $thread->queued_for_slot_at !== null => 'waiting',
                default => 'drawing',
            };
            $runs[] = ['threadId' => $thread->public_id, 'state' => $state, 'startedAt' => $thread->created_at?->toIso8601String() ?? '', 'step' => $state === 'failed' ? null : $thread->current_step];
        }

        return $runs;
    }
}
