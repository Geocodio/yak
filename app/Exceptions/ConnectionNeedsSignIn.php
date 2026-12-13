<?php

namespace App\Exceptions;

use App\Models\User;

/**
 * The account for a connection is missing or broken. The person is who must sign in, null when an admin must.
 */
final class ConnectionNeedsSignIn extends \RuntimeException
{
    public function __construct(string $message, public readonly ?User $person = null)
    {
        parent::__construct($message);
    }
}
