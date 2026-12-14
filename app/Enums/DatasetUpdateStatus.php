<?php

namespace App\Enums;

enum DatasetUpdateStatus: string
{
    case Starting = 'starting';
    case Running = 'running';
    case Changed = 'changed';
    case Unchanged = 'unchanged';
    case Failed = 'failed';

    public function isActive(): bool
    {
        return $this === self::Starting || $this === self::Running;
    }
}
