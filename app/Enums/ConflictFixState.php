<?php

namespace App\Enums;

/**
 * Where the fix of a pull request's merge conflicts stands. A row without one has nobody working on its conflicts.
 */
enum ConflictFixState: string
{
    /** Yak saw the conflicts by itself, and the fix waits for its turn. */
    case Noticed = 'noticed';

    /** A person asked for the fix, and it waits for its turn. */
    case Asked = 'asked';

    /** The turn that fixes them started, and its push has not been handled yet. */
    case Fixing = 'fixing';

    public function isWaiting(): bool
    {
        return $this !== self::Fixing;
    }
}
