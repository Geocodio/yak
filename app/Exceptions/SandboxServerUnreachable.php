<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A sandbox server has no fresh reading from its broker, so no command may start on it.
 */
class SandboxServerUnreachable extends RuntimeException
{
    public static function for(string $server): self
    {
        return new self("The sandbox server {$server} does not answer.");
    }
}
