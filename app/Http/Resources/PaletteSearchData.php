<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Arr;

/**
 * The command palette's search results. Mirrored by resources/js/types/paletteSearch.ts.
 */
final class PaletteSearchData
{
    /** What the palette reads of a thread's list row to say where the thread stands, as the sidebar does. */
    private const LIST_ROW_KEYS = ['status', 'viewerState', 'stateLine', 'needsYouReason', 'needsYouLabel', 'needsYouDetail', 'step', 'isFailed', 'isQueued', 'isPausedForUpdate', 'isDusty', 'snoozedUntil', 'lastActivityAt', 'pullRequests'];

    /**
     * @param  array{threads: list<Thread>, previewUrls: array<int, ?string>, repositories: list<Repository>, pullRequests: list<array{number: int, title: string, repo: string, url: string, threadId: ?string, reviewUrl: ?string, hasFindings: bool}>}  $results
     * @return array{
     *     threads: list<array{id: string, title: string, repo: string, branch: ?string, status: 'open'|'closed', previewUrl: ?string, pullRequestUrl: ?string, lastActivityAt: ?string, listRow: array<string, mixed>}>,
     *     repositories: list<array{slug: string, name: string, url: string, githubUrl: ?string, isActive: bool}>,
     *     pullRequests: list<array{number: int, title: string, repo: string, url: string, threadId: ?string, reviewUrl: ?string}>,
     * }
     */
    public static function from(array $results, User $user): array
    {
        $listRows = self::listRows($results['threads'], $user);

        return [
            // A thread deleted since the search has no list row.
            'threads' => array_map(fn (Thread $thread): array => [
                'id' => $thread->public_id,
                'title' => $thread->title,
                'repo' => $thread->repo,
                'branch' => $thread->branch,
                'status' => $thread->status->value,
                'previewUrl' => $results['previewUrls'][$thread->id] ?? null,
                'pullRequestUrl' => $thread->repositories->first()?->pull_request_url,
                'lastActivityAt' => $thread->last_activity_at?->toIso8601String(),
                'listRow' => $listRows[$thread->public_id],
            ], array_values(array_filter($results['threads'], fn (Thread $thread): bool => isset($listRows[$thread->public_id])))),
            'repositories' => array_map(fn (Repository $repository): array => [
                'slug' => $repository->slug,
                'name' => $repository->name,
                'url' => route('repos.edit', $repository),
                'githubUrl' => $repository->githubUrl(),
                'isActive' => $repository->is_active,
            ], $results['repositories']),
            'pullRequests' => array_map(function (array $pullRequest): array {
                unset($pullRequest['hasFindings']);

                return $pullRequest;
            }, $results['pullRequests']),
        ];
    }

    /**
     * @param  list<Thread>  $threads
     * @return array<string, array<string, mixed>> keyed by public id
     */
    private static function listRows(array $threads, User $user): array
    {
        $openIds = [];
        $closedIds = [];

        foreach ($threads as $thread) {
            if ($thread->isOpen()) {
                $openIds[] = $thread->id;
            } else {
                $closedIds[] = $thread->id;
            }
        }

        $rows = [
            ...ThreadList::rowsFor($user, $openIds, 'open'),
            ...ThreadList::rowsFor($user, $closedIds, 'closed'),
        ];
        $listRows = [];

        foreach ($rows as $row) {
            $listRows[$row['id']] = [
                ...Arr::only($row, self::LIST_ROW_KEYS),
                'children' => array_map(fn (array $child): array => Arr::only($child, ['state', 'stateText']), $row['children']),
            ];
        }

        return $listRows;
    }
}
