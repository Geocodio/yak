<?php

namespace App\DataTransferObjects;

/**
 * What a connection tool answered: the text for the agent and whether it was an error. `isServerText` is true when
 * the text came from the server, so it is not stored in the log.
 */
final readonly class ConnectionAnswer
{
    public function __construct(
        public string $text,
        public bool $isError,
        public bool $isServerText = false,
    ) {}
}
