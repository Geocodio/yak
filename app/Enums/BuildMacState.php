<?php

namespace App\Enums;

enum BuildMacState: string
{
    case Active = 'active';
    /** The Mac gets no new runs, but still hears which runs to stop and which VMs to delete. */
    case Paused = 'paused';
}
