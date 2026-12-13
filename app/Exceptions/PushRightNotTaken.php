<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The GitHub token that pushes could not be taken out of the sandbox of a thread that may not push. Nobody opens a
 * shell in that sandbox until it is gone. The message is one sentence that is safe to show to the person.
 */
final class PushRightNotTaken extends RuntimeException
{
    public const string SENTENCE = 'Yak could not lock the push right of this private thread, so no shell opened. Try again in a minute.';

    /** The code a terminal, an SSH wake and a teleport report. */
    public const string CODE = 'push_right_held';

    public function __construct()
    {
        parent::__construct(self::SENTENCE);
    }
}
