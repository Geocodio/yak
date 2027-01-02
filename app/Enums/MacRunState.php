<?php

namespace App\Enums;

enum MacRunState: string
{
    case Waiting = 'waiting';
    case Starting = 'starting';
    case Running = 'running';
    case Passed = 'passed';
    case Failed = 'failed';
    case Stopped = 'stopped';

    /** A Mac works on the run. */
    public const array ACTIVE = [self::Starting, self::Running];

    public const array UNFINISHED = [self::Waiting, ...self::ACTIVE];

    public function isActive(): bool
    {
        return in_array($this, self::ACTIVE, true);
    }

    public function isFinished(): bool
    {
        return ! in_array($this, self::UNFINISHED, true);
    }
}
