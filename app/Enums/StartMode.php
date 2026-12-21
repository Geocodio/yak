<?php

namespace App\Enums;

/**
 * Whether an automation starts the threads it asks for by itself, waits for a person to start them, or never starts any.
 */
enum StartMode: string
{
    case ByItself = 'by_itself';
    case Draft = 'draft';
    case Never = 'never';

    public function label(): string
    {
        return match ($this) {
            self::ByItself => 'By itself',
            self::Draft => 'Draft for me',
            self::Never => 'Never',
        };
    }
}
