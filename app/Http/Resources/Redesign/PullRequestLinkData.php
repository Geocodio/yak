<?php

namespace App\Http\Resources\Redesign;

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\MergeOrder;

/**
 * One pull request of a thread family. The array shape is the source of truth for `PullRequestLink` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type PullRequestLink array{number: int, url: string, state: 'open'|'draft'|'merged'|'closed', ciStatus: 'pending'|'passing'|'failing'|'none', repo: string, additions: int|null, deletions: int|null, changedFiles: int|null}
 */
final class PullRequestLinkData
{
    /**
     * The pull requests the viewer may see across the family of the thread, in merge order.
     *
     * @return list<PullRequestLink>
     */
    public static function forFamily(Thread $thread, User $viewer): array
    {
        $links = [];

        foreach (app(MergeOrder::class)->forStack($thread, $viewer) as $row) {
            if ($row->pull_request_number !== null && $row->pull_request_url !== null) {
                $links[] = self::fromRow($row);
            }
        }

        return $links;
    }

    /**
     * @return PullRequestLink
     */
    public static function fromRow(ThreadRepository $row): array
    {
        return [
            'number' => (int) $row->pull_request_number,
            'url' => (string) $row->pull_request_url,
            'state' => match ($row->pull_request_state) {
                'merged' => 'merged',
                'closed' => 'closed',
                default => $row->pull_request_is_draft ? 'draft' : 'open',
            },
            'ciStatus' => match ($row->ci_status) {
                'passing' => 'passing',
                'failing' => 'failing',
                null => 'none',
                default => 'pending',
            },
            'repo' => $row->repo,
            'additions' => $row->additions,
            'deletions' => $row->deletions,
            'changedFiles' => $row->changed_files,
        ];
    }
}
