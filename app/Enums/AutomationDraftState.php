<?php

namespace App\Enums;

/**
 * Where a draft of an automation stands: it waits for a person, was started, was skipped, or ran out of time.
 */
enum AutomationDraftState: string
{
    case Waiting = 'waiting';
    case Started = 'started';
    case Skipped = 'skipped';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting for you',
            self::Started => 'Started',
            self::Skipped => 'Skipped',
            self::Expired => 'Expired',
        };
    }
}
