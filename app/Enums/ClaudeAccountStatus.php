<?php

namespace App\Enums;

enum ClaudeAccountStatus: string
{
    case Active = 'active';
    case Invalid = 'invalid';
    case Expired = 'expired';
    /** Saved, and the key is being checked in a job; not usable until it passes. */
    case Checking = 'checking';
}
