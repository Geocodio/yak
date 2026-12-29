<?php

namespace App\Http\Resources\Redesign;

use App\Enums\ThreadBlockReason;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\WaitingPlace;
use Illuminate\Support\Facades\Gate;

/**
 * Where a thread waits for a free place. The array shape is the source of truth for `WaitingForPlace` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type WaitingForPlace array{place: int, total: int, canRunNext: bool, isNext: bool, since: string, running: list<never>}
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

        $isNext = $place['place'] === 1;

        return [
            'place' => $place['place'],
            'total' => $place['total'],
            'canRunNext' => ! $isNext && Gate::forUser($viewer)->allows('drive', $thread),
            'isNext' => $isNext,
            // shortcut: a tab of the previous release still reads these two, remove them in the next release.
            'since' => ($thread->blocked_at ?? now())->toIso8601String(),
            'running' => [],
        ];
    }
}
