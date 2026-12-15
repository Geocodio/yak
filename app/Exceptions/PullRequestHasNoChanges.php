<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A pull request was about to open for a branch that changes nothing against its base. Yak never opens an empty one.
 */
class PullRequestHasNoChanges extends RuntimeException
{
    public static function for(string $head, string $base): self
    {
        return new self("The branch {$head} has no changes against {$base}, so there is nothing to open a pull request for.");
    }
}
