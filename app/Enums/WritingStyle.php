<?php

namespace App\Enums;

/**
 * How Yak writes its replies in the threads a person starts: a Claude Code output style.
 */
enum WritingStyle: string
{
    case Default = 'default';
    case Concise = 'concise';
    case Explanatory = 'explanatory';
    case Learning = 'learning';
    case Custom = 'custom';

    /** The name Claude Code knows a built-in style by. The names are case sensitive. */
    public function builtInName(): ?string
    {
        return match ($this) {
            self::Concise => 'Concise',
            self::Explanatory => 'Explanatory',
            self::Learning => 'Learning',
            self::Default, self::Custom => null,
        };
    }
}
