<?php

namespace App\Enums;

/**
 * Which repositories an automation runs in: one, a list, or all of them.
 */
enum RepositoryMode: string
{
    case One = 'one';
    case List = 'list';
    case All = 'all';

    public function label(): string
    {
        return match ($this) {
            self::One => 'One repository',
            self::List => 'Some repositories',
            self::All => 'All repositories',
        };
    }
}
