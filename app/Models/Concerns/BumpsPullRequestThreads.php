<?php

namespace App\Models\Concerns;

use App\Services\Threads\ThreadPageRevision;

/**
 * For models that say how a pull request is reviewed. Saving or deleting one reloads the page of every thread that
 * holds the pull request, which shows its review state. The model has a `pr_url` column.
 */
trait BumpsPullRequestThreads
{
    protected static function bootBumpsPullRequestThreads(): void
    {
        static::saved(fn (self $model) => ThreadPageRevision::bumpForPullRequest($model->pr_url));
        static::deleted(fn (self $model) => ThreadPageRevision::bumpForPullRequest($model->pr_url));
    }
}
