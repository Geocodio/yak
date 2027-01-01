<?php

namespace App\Enums;

/** The rule that chose the server of a new thread sandbox. */
enum PlacementReason: string
{
    case Parent = 'parent';
    case WarmSandbox = 'warm_sandbox';
    case LeastFull = 'least_full';
    /** A server that goes first had no place or too little memory. */
    case NextBest = 'next_best';
    case OnlyOption = 'only_option';

    public function label(): string
    {
        return match ($this) {
            self::Parent => 'Parent is there',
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
            self::Parent => "{$server} holds the sandbox of the parent thread, so the sub-thread started there.",
            self::WarmSandbox => "{$server} had a sandbox ready for this thread, so it started there.",
            self::LeastFull => "{$server} was the least full server.",
            self::NextBest => "{$server} was the least full server with room.",
            self::OnlyOption => "{$server} was the only server that could take it.",
        };
    }
}
