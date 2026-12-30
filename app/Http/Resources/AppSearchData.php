<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\ThreadList;

/**
 * The app's search results: the command palette's matches as one flat list. `type` is `thread`, `repository` or
 * `pull_request`; treat an unknown type as a row to show by title. A thread row carries the `threadId` to open, its list `status` and `isPrivate` (as its list row shows them);
 * the others carry the web `path` (a pull request without a review has none) and, for a pull request, its GitHub `url`.
 */
final class AppSearchData
{
    /**
     * @param  array{threads: list<Thread>, previewUrls: array<int, ?string>, repositories: list<Repository>, pullRequests: list<array{number: int, title: string, repo: string, url: string, threadId: ?string, reviewUrl: ?string, hasFindings: bool}>}  $results
     * @return array{results: list<array{type: string, id: string, title: string, subtitle: string, threadId: ?string, path: ?string, url: ?string, status?: string, isPrivate?: bool}>}
     */
    public static function from(array $results): array
    {
        $items = [];
        $statuses = ThreadList::statusesFor(collect($results['threads']));

        foreach ($results['threads'] as $thread) {
            $items[] = [
                'type' => 'thread',
                'id' => $thread->public_id,
                'title' => $thread->title,
                'subtitle' => $thread->repo . ($thread->branch === null ? '' : ' / ' . $thread->branch),
                'threadId' => $thread->public_id,
                'path' => route('threads.show', $thread, false),
                'url' => $thread->repositories->first()?->pull_request_url,
                'status' => $statuses[$thread->id],
                'isPrivate' => $thread->isPrivate(),
            ];
        }

        foreach ($results['repositories'] as $repository) {
            $items[] = [
                'type' => 'repository',
                'id' => $repository->slug,
                'title' => $repository->name,
                'subtitle' => $repository->slug,
                'threadId' => null,
                'path' => route('repos.edit', $repository, false),
                'url' => $repository->githubUrl(),
            ];
        }

        foreach ($results['pullRequests'] as $pullRequest) {
            $items[] = [
                'type' => 'pull_request',
                'id' => $pullRequest['url'],
                'title' => $pullRequest['title'],
                'subtitle' => $pullRequest['repo'] . ' #' . $pullRequest['number'],
                'threadId' => $pullRequest['threadId'],
                // The app has no screen for the review page, so it gets the page of Yak's findings, which
                // also opens where there is no review page.
                'path' => ! $pullRequest['hasFindings'] ? null : route('pr-reviews.for-pr', [$pullRequest['repo'], $pullRequest['number']], false),
                'url' => $pullRequest['url'],
            ];
        }

        return ['results' => $items];
    }
}
