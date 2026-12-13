<?php

namespace App\Enums;

enum ConnectionAccess: string
{
    case Everyone = 'everyone';
    case Chosen = 'chosen';
}
