<?php

namespace App\Enums;

/**
 * Where a thread stands in the Open view of Observations, for the whole team and not for one person.
 */
enum ErrorFixSection: string
{
    case Asks = 'asks';
    case Look = 'look';
    case Ready = 'ready';
    case Working = 'working';
    case Done = 'done';
    case Nothing = 'nothing';

    /** Whether the sidebar gives the thread a row: it is neither over nor merged. */
    public function isOpenError(): bool
    {
        return $this !== self::Done && $this !== self::Nothing;
    }
}
