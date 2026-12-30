<?php

namespace App\Enums;

enum TaskMode: string
{
    case Fix = 'fix';
    case Research = 'research';
    case Setup = 'setup';
    case Review = 'review';
    /** Picks and proves the cases that show what a pull request changes. */
    case ReviewCases = 'review_cases';
    /** Films a pull request that was made outside Yak. */
    case ReviewVideo = 'review_video';

    /**
     * The work on a pull request that runs in a sandbox of its own. All of it shares the places of the reviews.
     *
     * @return list<self>
     */
    public static function reviewWork(): array
    {
        return [self::Review, self::ReviewCases, self::ReviewVideo];
    }

    /**
     * Work that Yak starts by itself. It has no thread, takes no replies and stays in its repository.
     *
     * @return list<self>
     */
    public static function withoutThread(): array
    {
        return [self::Setup, ...self::reviewWork()];
    }
}
