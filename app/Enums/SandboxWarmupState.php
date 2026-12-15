<?php

namespace App\Enums;

enum SandboxWarmupState: string
{
    case Starting = 'starting';
    case Ready = 'ready';
    case Failed = 'failed';
    /** The container belongs to a thread now. */
    case Adopted = 'adopted';
}
