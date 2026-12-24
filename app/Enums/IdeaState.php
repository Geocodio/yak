<?php

namespace App\Enums;

use App\Models\Thread;

/**
 * Where an idea stands now. It is worked out when it is read, so no job has to wake an idea when its day comes.
 */
enum IdeaState: string
{
    case Growing = 'growing';
    case Resting = 'resting';
    /** Its day has come, and nobody opened it or wrote in it since. */
    case Awake = 'awake';
    case LetGo = 'let_go';

    public static function of(Thread $idea): self
    {
        return match (true) {
            $idea->idea_let_go_at !== null => self::LetGo,
            $idea->idea_rested_at === null => self::Growing,
            $idea->idea_wakes_at !== null && $idea->idea_wakes_at->isNowOrPast() => self::Awake,
            default => self::Resting,
        };
    }
}
