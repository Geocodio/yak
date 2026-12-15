<?php

namespace App\Enums;

enum ApiResponseState: string
{
    case Waiting = 'waiting';
    case Queued = 'queued';
    case Sending = 'sending';
    case Answered = 'answered';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function isFinal(): bool
    {
        return match ($this) {
            self::Answered, self::Failed, self::Canceled => true,
            self::Waiting, self::Queued, self::Sending => false,
        };
    }
}
