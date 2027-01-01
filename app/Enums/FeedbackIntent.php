<?php

namespace App\Enums;

/**
 * What a person's comment on a pull request asks of Yak. A comment nobody has read yet has none, and starts nothing.
 */
enum FeedbackIntent: string
{
    /** A clear request for a change: Yak makes it. */
    case Request = 'request';

    /** Yak writes an answer, which a person checks and sends. */
    case Question = 'question';

    /** Praise, or an idea for later: nothing starts. */
    case Note = 'note';

    /** A person decides what it is. */
    case Unclear = 'unclear';
}
