<?php

namespace App\Http\Resources;

use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;

/**
 * The review page of each pull request that a thread shows, by the pull request's URL on GitHub. A pull request in a
 * repository whose review page the person cannot open has no entry.
 *
 * @phpstan-import-type PullRequestLink from PullRequestLinkData
 */
final class ReviewPagesData
{
    /**
     * @param  list<PullRequestLink>  $familyPullRequests  as the thread page sends them, so they are read once
     * @return array<string, string>
     */
    public static function for(Thread $thread, array $familyPullRequests): array
    {
        $own = $thread->repositories
            ->filter(fn (ThreadRepository $row): bool => $row->pull_request_number !== null && $row->pull_request_url !== null)
            ->map(fn (ThreadRepository $row): array => PullRequestLinkData::fromRow($row));
        $links = collect($familyPullRequests)->concat($own);

        if ($links->isEmpty()) {
            return [];
        }

        // The repository's visibility scope leaves out what the person cannot open on GitHub.
        $slugs = Repository::query()->whereIn('slug', $links->pluck('repo')->unique())->where('is_workspace', false)->pluck('slug')->all();
        $pages = [];

        foreach ($links as $link) {
            if (in_array($link['repo'], $slugs, true)) {
                $pages[$link['url']] = route('reviews.show', [$link['repo'], $link['number']], false);
            }
        }

        return $pages;
    }
}
