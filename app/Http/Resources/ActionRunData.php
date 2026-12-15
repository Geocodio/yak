<?php

namespace App\Http\Resources;

use App\Models\ActionRun;

/**
 * An action run as a page sees it. The array shape is the source of truth for the `ActionRun` type in
 * resources/js/types/async.ts.
 */
final class ActionRunData
{
    public const STALE_MESSAGE = 'Yak stopped hearing from this job. Try again.';

    /**
     * @return array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}
     */
    public static function for(ActionRun $run): array
    {
        $isStale = $run->isStale();

        return [
            'id' => $run->id,
            'kind' => $run->kind,
            'status' => $isStale ? 'failed' : $run->status,
            'message' => $isStale ? self::STALE_MESSAGE : $run->message,
            'result' => $run->result,
            'startedAt' => $run->created_at->toIso8601String(),
            'finishedAt' => $run->finished_at?->toIso8601String(),
        ];
    }
}
