<?php

namespace App\Http\Resources;

use App\Channels\Linear\LinearIssueClient;
use App\Jobs\Threads\RefreshThreadLinearIssuesJob;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * The Linear tickets of a thread family as the page shows them. The array shapes are the source of truth for
 * `LinearIssueLink`, `LinearIssueCheck` and `LinearIssueSearchResult` in resources/js/types/threads.ts. Reads rows
 * only; a stale row queues a refresh that Linear answers later.
 *
 * @phpstan-type LinearIssueLink array{rowId: int, identifier: string, title: string, url: string, stateName: ?string, stateType: ?string, assigneeName: ?string}
 * @phpstan-type LinearIssueCheck array{rowId: int, identifier: string, stateName: ?string, assigneeName: ?string}
 * @phpstan-type LinearIssueSearchResult array{identifier: string, title: string, url: string, stateName: ?string, stateType: ?string}
 */
final class ThreadLinearIssuesData
{
    /**
     * @param  Collection<int, ThreadLinearIssue>  $rows  The family's rows, as ThreadLinearIssues::forThread returns them
     * @return array{canEdit: bool, canCreate: bool, issues: list<LinearIssueLink>}
     */
    public static function forFamily(Thread $thread, ?User $viewer, Collection $rows): array
    {
        $canEdit = app(ThreadAccess::class)->canDrive($viewer, $thread);
        $hasConnection = LinearOauthConnection::active() !== null;

        if ($hasConnection && $rows->contains(fn (ThreadLinearIssue $row): bool => $row->refreshed_at === null || $row->refreshed_at->lt(now()->subSeconds(RefreshThreadLinearIssuesJob::STALE_SECONDS)))) {
            RefreshThreadLinearIssuesJob::dispatch($thread->rootThread()->id);
        }

        return [
            'canEdit' => $canEdit,
            'canCreate' => $canEdit && $hasConnection,
            'issues' => array_values($rows->map(fn (ThreadLinearIssue $row): array => [
                'rowId' => $row->id,
                'identifier' => $row->identifier,
                'title' => $row->title,
                'url' => $row->url,
                'stateName' => $row->state_name,
                'stateType' => $row->state_type,
                'assigneeName' => $row->assignee_name,
            ])->all()),
        ];
    }

    /**
     * The ticket Yak holds for an answer, when there is one.
     *
     * @param  Collection<int, ThreadLinearIssue>  $rows  The family's rows, as ThreadLinearIssues::forThread returns them
     * @return LinearIssueCheck|null
     */
    public static function check(Collection $rows): ?array
    {
        $row = $rows->first(fn (ThreadLinearIssue $row): bool => $row->check_state === 'asking');

        return $row === null ? null : [
            'rowId' => $row->id,
            'identifier' => $row->identifier,
            'stateName' => filled($row->state_name) ? $row->state_name : null,
            'assigneeName' => $row->assignee_name,
        ];
    }

    /**
     * Runs in the queued fetcher of a search: a reference resolves to its ticket, anything else is a text search.
     *
     * @return list<LinearIssueSearchResult>
     */
    public static function search(string $query): array
    {
        $client = app(LinearIssueClient::class);
        if ($client->isReference($query)) {
            $lookup = $client->lookup($query);
            $lookup->outcome === 'failed' && throw new RuntimeException('Linear could not be reached.');
            $snapshots = array_filter([$lookup->snapshot]);
        } else {
            $snapshots = $client->searchOrFail($query);
        }

        return array_map(fn ($issue): array => [
            'identifier' => $issue->identifier,
            'title' => $issue->title,
            'url' => $issue->url,
            'stateName' => $issue->stateName,
            'stateType' => $issue->stateType,
        ], $snapshots);
    }
}
