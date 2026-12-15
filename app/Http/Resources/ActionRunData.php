<?php

namespace App\Http\Resources;

use App\Models\ActionRun;
use Illuminate\Database\Eloquent\Model;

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

    /**
     * The latest run of each kind on a subject, keyed by kind. A kind ending in `*` matches a prefix, so
     * `review-pr:*` returns every `review-pr:{number}` run.
     *
     * @param  list<string>  $kinds
     * @return array<string, array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}>
     */
    public static function forKinds(Model $subject, array $kinds): array
    {
        $runs = ActionRun::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where(function ($query) use ($kinds): void {
                foreach ($kinds as $kind) {
                    str_ends_with($kind, '*') ? $query->orWhere('kind', 'like', substr($kind, 0, -1) . '%') : $query->orWhere('kind', $kind);
                }
            })
            ->orderBy('id')
            ->get();

        $latest = [];
        foreach ($runs as $run) {
            $latest[$run->kind] = self::for($run);
        }

        return $latest;
    }
}
