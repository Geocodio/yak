<?php

namespace App\Enums;

/**
 * Why a thread's queue of waiting requests does not start the next one until someone resumes it.
 */
enum QueuePauseReason: string
{
    case Stopped = 'stopped';
    case Failed = 'failed';
    case Decision = 'decision';
}
