<?php

namespace App\Enums;

enum AutomationRunState: string
{
    case Waiting = 'waiting';
    case Running = 'running';
    case Quiet = 'quiet';
    case Result = 'result';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
