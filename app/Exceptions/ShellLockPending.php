<?php

namespace App\Exceptions;

use RuntimeException;

/** The person's GitHub token waits until teammates' shells in the sandbox are frozen or ended. */
class ShellLockPending extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Teammates\' shells are still being warned, so the GitHub token is not written yet');
    }
}
