<?php

namespace App\Enums;

/** The rule that chose the server of a new thread sandbox. */
enum PlacementReason: string
{
    /** The parent may have no sandbox yet: then it is a server that the parent could get one on. */
    case Parent = 'parent';
    case WarmSandbox = 'warm_sandbox';
    case LeastFull = 'least_full';
    /** A server that goes first had no place or too little memory. */
    case NextBest = 'next_best';
    case OnlyOption = 'only_option';

    public function label(): string
    {
        return match ($this) {
            self::Parent => 'Follows parent',
            self::WarmSandbox => 'Warm sandbox',
            self::LeastFull => 'Least full',
            self::NextBest => 'Next best',
            self::OnlyOption => 'Only option',
        };
    }

    /** @param  string  $server  as a sentence starts with it */
    public function sentence(string $server): string
    {
        return match ($this) {
            self::Parent => "{$server} was the server for the parent thread, and a sub-thread starts as a copy of its parent.",
            self::WarmSandbox => "{$server} had a sandbox ready for this thread, so it started there.",
            self::LeastFull => "{$server} was the least full server.",
            self::NextBest => "{$server} was the least full server with room.",
            self::OnlyOption => "{$server} was the only server that could take it.",
        };
    }
}
