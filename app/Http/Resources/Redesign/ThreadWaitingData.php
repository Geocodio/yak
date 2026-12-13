<?php

namespace App\Http\Resources\Redesign;

use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\WaitingPlace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * Where a thread waits for a free place. The array shape is the source of truth for `WaitingForPlace` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type WaitingForPlace array{place: int, total: int, since: string, running: list<array{title: ?string, seconds: int}>, canRunNext: bool, isNext: bool}
 */
final class ThreadWaitingData
{
    /**
     * Null while the thread does not wait for a place.
     *
     * @return WaitingForPlace|null
     */
    public static function for(Thread $thread, User $viewer): ?array
    {
        if ($thread->blocked_reason !== ThreadBlockReason::WaitingForSandbox) {
            return null;
        }

        $place = app(WaitingPlace::class)->placeOf($thread);

        if ($place === null) {
            return null;
        }

        $slots = app(SandboxCapacity::class)->awakeSlots();
        $started = TaskRun::query()->whereIn('thread_id', $slots->pluck('id'))->where('turn_state', TurnState::Running)->pluck('started_at', 'thread_id');
        $gate = Gate::forUser($viewer);

        $running = array_values($slots->filter(fn (Thread $slot): bool => $started->has($slot->id))
            ->take(5)
            ->map(fn (Thread $slot): array => [
                // A thread the viewer cannot open has no title here.
                'title' => $gate->allows('view', $slot) ? $slot->title : null,
                'seconds' => (int) CarbonImmutable::parse($started->get($slot->id))->diffInSeconds(now(), true),
            ])
            ->all());

        $isNext = $place['place'] === 1;

        return [
            'place' => $place['place'],
            'total' => $place['total'],
            'since' => ($thread->blocked_at ?? now())->toIso8601String(),
            'running' => $running,
            'canRunNext' => ! $isNext && $gate->allows('drive', $thread),
            'isNext' => $isNext,
        ];
    }
}
