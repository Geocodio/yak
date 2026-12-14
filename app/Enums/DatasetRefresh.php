<?php

namespace App\Enums;

/** What a refresh of a sandbox's data copy did. */
enum DatasetRefresh
{
    /** The sandbox has no data copy, and none was given. */
    case None;

    /** The copy stays as it was: current already, running, or the change failed. */
    case Kept;

    /** A sandbox without a copy got one. */
    case Attached;

    /** An older copy was swapped for a copy of the current data. */
    case Replaced;

    public function isChange(): bool
    {
        return $this === self::Attached || $this === self::Replaced;
    }
}
