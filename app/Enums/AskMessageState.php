<?php

namespace App\Enums;

enum AskMessageState: string
{
    /** Sent, but Claude does not work on it yet: an earlier question runs, or the session starts. */
    case Waiting = 'waiting';
    case Running = 'running';
    case Answered = 'answered';
    case Failed = 'failed';
    /** The person stopped it. What Claude wrote until then stays. */
    case Stopped = 'stopped';

    public function isOpen(): bool
    {
        return $this === self::Waiting || $this === self::Running;
    }
}
