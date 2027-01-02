<?php

namespace App\Http\Resources;

use App\Channels\Linear\LinearIssueClient;
use App\DataTransferObjects\LinearIssueSnapshot;
use App\Jobs\Threads\RefreshThreadLinearIssuesJob;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadAccess;
use App\Support\Markdown;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * The Linear tickets of a thread family as the page shows them. The array shapes are the source of truth for
 * `LinearIssueLink`, `LinearIssueCheck`, `LinearIssueSearchResult`, `LinearMentions` and `LinearIssuePreview` in resources/js/types/threads.ts. Reads rows
 * only; a stale row queues a refresh that Linear answers later.
 *
 * @phpstan-type LinearIssueLink array{rowId: int, identifier: string, title: string, url: string, stateName: ?string, stateType: ?string, assigneeName: ?string}
 * @phpstan-type LinearIssueCheck array{rowId: int, identifier: string, stateName: ?string, assigneeName: ?string}
 * @phpstan-type LinearIssueSearchResult array{identifier: string, title: string, url: string, stateName: ?string, stateType: ?string}
 * @phpstan-type LinearMentions array{issueUrl: string, teamKeys: list<string>}
 * @phpstan-type LinearIssuePreview array{identifier: string, title: string, stateName: ?string, stateType: ?string, priorityLabel: ?string, assigneeName: ?string, estimate: int|float|null, labels: list<string>, excerpt: string, createdAt: string, updatedAt: string}
 */
final class ThreadLinearIssuesData
{
    private const MENTIONS_FRESH_SECONDS = 3600;

    private const EXCERPT_CHARACTERS = 280;

    /**
     * @param  Collection<int, ThreadLinearIssue>  $rows  The family's rows, as ThreadLinearIssues::forThread returns them
     * @return array{canEdit: bool, canCreate: bool, issues: list<LinearIssueLink>}
     */
    public static function forFamily(Thread $thread, ?User $viewer, Collection $rows, ?LinearOauthConnection $connection): array
    {
        $canEdit = app(ThreadAccess::class)->canDrive($viewer, $thread);
        $hasConnection = $connection !== null;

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
     * @param  User  $viewer  leaves out the issues of private teams this person is not in
     * @return list<LinearIssueSearchResult>
     */
    public static function search(string $query, User $viewer): array
    {
        $client = app(LinearIssueClient::class);
        if ($client->isReference($query)) {
            $lookup = $client->lookup($query);
            $lookup->outcome === 'failed' && throw new RuntimeException('Linear could not be reached.');
            $snapshots = array_filter([$lookup->snapshot]);
        } else {
            $snapshots = $client->searchOrFail($query);
        }

        $snapshots = array_values(array_filter($snapshots, fn (LinearIssueSnapshot $issue): bool => app(LinearTickets::class)->canSee($viewer, $issue)));

        return array_map(fn ($issue): array => [
            'identifier' => $issue->identifier,
            'title' => $issue->title,
            'url' => $issue->url,
            'stateName' => $issue->stateName,
            'stateType' => $issue->stateType,
        ], $snapshots);
    }

    /**
     * What turns a ticket name in the thread's text into a link; null while no team key is known. Without the keys, a
     * name such as UTF-8 would become a link too.
     *
     * @return LinearMentions|null
     */
    public static function mentions(Thread $thread, ?LinearOauthConnection $connection): ?array
    {
        if ($connection === null) {
            return null;
        }

        $names = RemoteRead::read(
            "linear-ticket-names:{$connection->workspace_id}",
            self::MENTIONS_FRESH_SECONDS,
            static fn (): array => app(LinearIssueClient::class)->ticketNamesOrFail(),
            RemoteAudience::forThread($thread),
        )['data'];

        return $names === null ? null : ['issueUrl' => "https://linear.app/{$names['urlKey']}/issue/", 'teamKeys' => $names['teamKeys']];
    }

    /**
     * Runs in the queued fetcher of a hover card. Null when Linear has no such ticket, or Yak or this person may not see it.
     *
     * @return LinearIssuePreview|null
     */
    public static function preview(string $identifier, User $viewer): ?array
    {
        $issue = app(LinearIssueClient::class)->detailsOrFail($identifier);

        return $issue === null || ! app(LinearTickets::class)->canSee($viewer, LinearIssueSnapshot::fromGraphql($issue)) ? null : [
            'identifier' => $issue['identifier'],
            'title' => $issue['title'],
            'stateName' => $issue['state']['name'] ?? null,
            'stateType' => $issue['state']['type'] ?? null,
            'priorityLabel' => ($issue['priority'] ?? 0) > 0 ? $issue['priorityLabel'] : null,
            'assigneeName' => $issue['assignee']['name'] ?? null,
            'estimate' => $issue['estimate'] ?? null,
            'labels' => array_column($issue['labels']['nodes'] ?? [], 'name'),
            // Linear starts a callout with a marker such as [!NOTE], which is not text to read.
            'excerpt' => Markdown::toPlainText(preg_replace('/\[!\w+\]/', '', (string) ($issue['description'] ?? '')), self::EXCERPT_CHARACTERS),
            'createdAt' => $issue['createdAt'],
            'updatedAt' => $issue['updatedAt'],
        ];
    }
}
