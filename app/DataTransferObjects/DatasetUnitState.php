<?php

namespace App\DataTransferObjects;

/**
 * What the download unit of a data sandbox is doing. `Lost` means the unit or
 * its sandbox no longer exists, so the download did not finish.
 */
enum DatasetUnitState: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case TimedOut = 'timed_out';
    case Lost = 'lost';
}
