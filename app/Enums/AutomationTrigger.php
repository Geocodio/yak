<?php

namespace App\Enums;

enum AutomationTrigger: string
{
    case Time = 'time';
    case Call = 'call';
    case Check = 'check';
    case Event = 'event';
}
