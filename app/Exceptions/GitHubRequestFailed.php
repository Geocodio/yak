<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * GitHub did not answer a read as the person (a timeout, a rate limit, SAML single sign-on); the message is GitHub's own.
 * `type` is the kind of error a GraphQL answer names, such as `NOT_FOUND` or `UNPROCESSABLE`.
 * `isForbidden` says that GitHub refused the person or the app, so asking again does not help until somebody changes that.
 */
final class GitHubRequestFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $isForbidden = false, public readonly ?string $type = null)
    {
        parent::__construct($message);
    }
}
