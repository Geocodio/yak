<?php

namespace App\Http\Resources;

use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\User;
use App\Services\Threads\PullRequests\ArmedMerges;

/**
 * A merge that waits for checks, as the thread card and the PR menu show it. The array shape is the source of truth for
 * the `ArmedMerge` type in resources/js/types/thread-pull-requests.ts.
 *
 * @phpstan-type ArmedMergeShape array{id: int, rowId: int, repo: string, number: int|null, url: string|null, state: 'armed'|'paused'|'held'|'merged'|'cancelled'|'failed', reason: string|null, detail: array<string, mixed>|null, method: string|null, methodLabel: string, headSha: string|null, waitsForPush: bool, tellsOnly: bool, keepsOpen: bool|null, source: 'menu'|'thread', isOutside: bool, armedBy: array{id: int, name: string}, armedAt: string, resolvedAt: string|null, resolvedBy: string|null}
 *
 * `isOutside` says that the pull request is not one of the thread that asked, so its card names the repository. `rowId` is 0
 * for one that no thread holds.
 *
 * `detail` depends on `reason`: `comment`/`review` carry `author`, `excerpt`, `url` and `reviewState`; `commit` carries
 * `fromSha` and `toSha`; `check_failed` carries `checks`; `changes_requested` carries `by`; `approval_needed` carries `approvals` and `required`; `blocked` carries
 * `blockers`; `merged` carries `sha` and
 * `branchDeleted`; `refused` and `needs_token` carry `message`.
 */
final class ArmedMergeData
{
    /**
     * @return ArmedMergeShape
     */
    public static function for(ArmedMerge $armed): array
    {
        $row = $armed->pullRequest();
        $resolvedBy = $armed->resolved_by_user_id === null ? null : User::query()->whereKey($armed->resolved_by_user_id)->value('name');

        return [
            'id' => $armed->id,
            'rowId' => (int) $armed->thread_repository_id,
            'repo' => Repository::githubNameFor((string) $row?->repo),
            'number' => $row?->pull_request_number,
            'url' => $row?->pull_request_url,
            'state' => $armed->state,
            'reason' => $armed->reason,
            'detail' => $armed->detail,
            'method' => $armed->method,
            'methodLabel' => ArmedMerges::METHOD_LABELS[$armed->method ?? ''] ?? 'Merge',
            'headSha' => $armed->head_sha,
            'waitsForPush' => $armed->head_sha === null && $armed->thread_repository_id !== null,
            'tellsOnly' => (bool) $armed->tells_only,
            'keepsOpen' => $armed->keeps_open,
            'source' => $armed->source,
            'isOutside' => $armed->isOutside(),
            'armedBy' => ['id' => $armed->user_id, 'name' => (string) $armed->user?->name],
            'armedAt' => $armed->armed_at->toIso8601String(),
            'resolvedAt' => $armed->resolved_at?->toIso8601String(),
            'resolvedBy' => is_string($resolvedBy) ? $resolvedBy : null,
        ];
    }
}
