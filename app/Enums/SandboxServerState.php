<?php

namespace App\Enums;

enum SandboxServerState: string
{
    case Active = 'active';
    /** The server takes no new sandboxes while the ones it has finish. */
    case Draining = 'draining';
}
