<?php

namespace App\Enums;

enum AutomationRunReason: string
{
    case Time = 'time';
    case Call = 'call';
    case Check = 'check';
    case Manual = 'manual';
}
