<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * The built app of one commit in a stopped sandbox. The copies of reviewers are clones of it, so a commit is built once.
 * Nobody opens it: it has no owner and no address that the proxy serves. `Hibernated` means that it is ready.
 *
 * `pr_number` is null for the nightly build of the default branch.
 */
class ReviewBuild extends ReviewCopy
{
    public const string SIDE = 'build';

    protected static function booted(): void
    {
        static::addGlobalScope('review-builds', fn (Builder $query) => $query->where($query->qualifyColumn('review_side'), self::SIDE));
    }
}
