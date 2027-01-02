<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A pull request was about to open for a branch that changes nothing against its base. Yak never opens an empty one.
 * That is an expected end of a run and the person reads the reason, so it stays out of the error tracker.
 */
class PullRequestHasNoChanges extends RuntimeException implements ShouldntReport
{
    public static function for(string $head, string $base): self
    {
        return new self("The branch {$head} has no changes against {$base}, so there is nothing to open a pull request for.");
    }
}
