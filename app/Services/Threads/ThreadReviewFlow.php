<?php

namespace App\Services\Threads;

use App\Enums\RepositoryRole;
use App\Models\ThreadRepository;

/**
 * The switch for "code review in threads" and the one question the review triggers ask: does a thread hold this
 * pull request. Every rule behind the switch is a no-op while `yak.pr_review.thread_reviews` is off.
 */
class ThreadReviewFlow
{
    public static function enabled(): bool
    {
        return (bool) config('yak.pr_review.thread_reviews', false);
    }

    /**
     * Whether a thread or one of its sub-threads holds the pull request, as it does for a `thread_repositories` row
     * with that URL that is not a context repository. False while the switch is off.
     */
    public static function holds(string $pullRequestUrl): bool
    {
        return self::enabled()
            && $pullRequestUrl !== ''
            && ThreadRepository::query()
                ->where('pull_request_url', $pullRequestUrl)
                ->where('role', '!=', RepositoryRole::Context->value)
                ->exists();
    }
}
