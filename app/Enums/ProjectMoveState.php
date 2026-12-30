<?php

namespace App\Enums;

/**
 * Where a move of a thread between projects stands.
 */
enum ProjectMoveState: string
{
    case Done = 'done';

    /** The owner of a private thread still has to say yes. Nothing has moved. */
    case Asking = 'asking';

    case Declined = 'declined';

    case Undone = 'undone';

    /** The question lost its point: the thread or its issue moved again before the owner answered. */
    case Overtaken = 'overtaken';
}
