<?php

namespace App\Exceptions;

use RuntimeException;

/** The person's own shell user does not exist in the sandbox yet; a key sync makes it. */
class ShellUserMissing extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The shell user of this person is not in the sandbox yet.');
    }
}
