<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\PullRequests\MergeOrder;

/**
 * The review page of each pull request that a thread shows, by the pull request's URL on GitHub. A pull request in a
 * repository whose review page the person cannot open has no entry.
 */
final class ReviewPagesData
{
    /**
     * @return array<string, string>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $rows = app(MergeOrder::class)->forStack($thread, $viewer)->concat($thread->repositories)
            ->filter(fn ($row): bool => $row->pull_request_number !== null && $row->pull_request_url !== null);
        // The repository's visibility scope leaves out what the person cannot open on GitHub.
        $slugs = Repository::query()->whereIn('slug', $rows->pluck('repo')->unique())->where('is_workspace', false)->pluck('slug')->all();
        $pages = [];

        foreach ($rows as $row) {
            if (in_array($row->repo, $slugs, true)) {
                $pages[(string) $row->pull_request_url] = route('reviews.show', [$row->repo, $row->pull_request_number], false);
            }
        }

        return $pages;
    }
}
