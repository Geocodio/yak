<?php

namespace App\Exceptions;

/**
 * A sandbox server has no fresh reading from its broker, so no command may start on it.
 */
class SandboxServerUnreachable extends SandboxCommandFailed
{
    /** The code a terminal and an SSH wake report. */
    public const string CODE = 'server_unreachable';

    /** Safe to show to the person: it names no server. */
    public const string SENTENCE = 'The server of this sandbox does not answer. Try again in a minute.';

    public static function named(string $server): self
    {
        return new self("The sandbox server {$server} does not answer.");
    }
}
