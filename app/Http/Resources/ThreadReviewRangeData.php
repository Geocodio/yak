<?php

namespace App\Http\Resources;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadReviews;

/**
 * Body of `threads.reviews.range`: the commits and files pushed to a pull request since Yak's review, read from GitHub's
 * compare API. The request never calls GitHub: it answers from the cache and queues the read. The array shapes are the
 * source of truth for `ReviewRange` in `resources/js/types/reviews.ts`.
 *
 * `status` is GitHub's, such as `added`, `modified`, `removed` or `renamed`; a file too large for GitHub has a null `patch`.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 *
 * @phpstan-type ReviewRange array{
 *     from: string,
 *     to: string,
 *     commits: list<array{sha: string, message: string, author: string, at: ?string}>,
 *     files: list<array{path: string, oldPath: ?string, status: string, additions: int, deletions: int, patch: ?string}>,
 *     isTruncated: bool,
 * }
 */
final class ThreadReviewRangeData
{
    /** The commits of a range never change, so a read stays fresh for a day. */
    private const FRESH_SECONDS = 86400;

    /**
     * @param  ReviewRow  $row
     * @return array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: ReviewRange|null, updatedAt: ?string, error: ?string}
     */
    public static function for(Thread $thread, array $row): array
    {
        $from = $row['reviewedSha'];
        $to = $row['pullRequest']['headSha'];
        $repository = Repository::query()->where('slug', $row['pullRequest']['repo'])->first();
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($from === null || $to === null || $from === $to || $repository === null || $installationId === 0) {
            return ['state' => 'ready', 'data' => null, 'updatedAt' => null, 'error' => null];
        }

        $slug = $repository->github_full_name;

        /** @var array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: ReviewRange|null, updatedAt: ?string, error: ?string} */
        return RemoteRead::read(
            "review-range:{$slug}:{$from}:{$to}",
            self::FRESH_SECONDS,
            static fn (): array => ['from' => $from, 'to' => $to, ...app(AppService::class)->compareForReview($installationId, $slug, $from, $to)],
            RemoteAudience::forThread($thread),
        );
    }
}
