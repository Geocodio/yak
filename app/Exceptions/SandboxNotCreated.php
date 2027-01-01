<?php

namespace App\Exceptions;

use Throwable;

/**
 * A sandbox could not be made. The message is safe to show: it holds no command, no value of a
 * variable and nothing another server wrote.
 */
class SandboxNotCreated extends SandboxCommandFailed
{
    public function __construct(
        string $message,
        /** An Incus command reached its time limit. */
        public readonly bool $isTimeout = false,
        /** False when the server did nothing wrong, such as when it holds no usable template copy. */
        public readonly bool $isServerFault = true,
        ?Throwable $previous = null,
        /** The template copy is not the one to use any more, so asking for a place again finds another one. */
        public readonly bool $isCopyGone = false,
        /** Another container has the name on that server. */
        public readonly bool $isNameTaken = false,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
