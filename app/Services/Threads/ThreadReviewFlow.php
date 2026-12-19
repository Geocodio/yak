<?php

namespace App\Services\Threads;

use App\Enums\RepositoryRole;
use App\Models\ThreadRepository;

/**
 * The one question the review triggers ask of "code review in threads": does a thread hold this pull request. A pull
 * request no thread holds keeps the review behaviour it had before threads could address reviews.
 */
class ThreadReviewFlow
{
    /**
     * Whether a thread or one of its sub-threads holds the pull request, as it does for a `thread_repositories` row
     * with that URL that is not a context repository.
     */
    public static function holds(string $pullRequestUrl): bool
    {
        return $pullRequestUrl !== ''
            && ThreadRepository::query()
                ->where('pull_request_url', $pullRequestUrl)
                ->where('role', '!=', RepositoryRole::Context->value)
                ->exists();
    }
}
