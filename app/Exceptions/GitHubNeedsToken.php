<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The person has no usable GitHub user token, or GitHub refused the one they have.
 */
final class GitHubNeedsToken extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Connect your GitHub account to do this as yourself.');
    }
}
