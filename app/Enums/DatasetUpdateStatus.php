<?php

namespace App\Enums;

enum DatasetUpdateStatus: string
{
    case Starting = 'starting';
    case Running = 'running';
    case Changed = 'changed';
    case Unchanged = 'unchanged';
    case Failed = 'failed';
    case TimedOut = 'timed_out';
    case Lost = 'lost';

    public function isActive(): bool
    {
        return $this === self::Starting || $this === self::Running;
    }
}
