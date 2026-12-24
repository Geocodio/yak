<?php

namespace App\Exceptions;

/**
 * A sandbox server has no fresh reading from its broker, so no command may start on it.
 */
class SandboxServerUnreachable extends SandboxCommandFailed
{
    public static function named(string $server): self
    {
        return new self("The sandbox server {$server} does not answer.");
    }
}
