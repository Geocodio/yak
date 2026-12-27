<?php

namespace App\Enums;

enum AskSandboxState: string
{
    case Starting = 'starting';
    case Awake = 'awake';
    /** Frozen: it keeps its memory and wakes in a few milliseconds. */
    case Asleep = 'asleep';
}
