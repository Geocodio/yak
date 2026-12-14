<?php

namespace App\Enums;

enum PublicTextCheckState: string
{
    case Waiting = 'waiting';
    case Sent = 'sent';
    case LeftOut = 'left_out';
}
