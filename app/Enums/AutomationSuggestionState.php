<?php

namespace App\Enums;

/**
 * Where a suggestion of an automation stands.
 */
enum AutomationSuggestionState: string
{
    case Open = 'open';
    case Accepted = 'accepted';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Accepted => 'Accepted',
            self::Dismissed => 'Dismissed',
        };
    }
}
