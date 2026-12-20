<?php

namespace App\Enums;

/**
 * Why connections are off for a turn of a thread in a public repository.
 */
enum ConnectionsOffReason: string
{
    case StartedByOutside = 'started_by_outside';
    case TurnNotFromPerson = 'turn_not_from_person';
    case PersonWithoutWriteAccess = 'person_without_write_access';

    /** The line above the composer; `$subject` is the origin label or the first name of the person. */
    public function text(string $subject): string
    {
        return match ($this) {
            self::StartedByOutside => "Started by {$subject}",
            self::TurnNotFromPerson => "Turn started by {$subject}",
            self::PersonWithoutWriteAccess => "{$subject} joined without write access",
        };
    }
}
