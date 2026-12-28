<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A pull request was about to open for a branch that changes nothing against its base. Yak never opens an empty one.
 * It is an expected end of a run, so it is not reported as an error.
 */
class PullRequestHasNoChanges extends RuntimeException implements ShouldntReport
{
    public static function for(string $head, string $base): self
    {
        return new self("The branch {$head} has no changes against {$base}, so there is nothing to open a pull request for.");
    }
}
