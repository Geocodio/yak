<?php

namespace App\Enums;

enum ConnectionKind: string
{
    case Mcp = 'mcp';
    case Linear = 'linear';
    case Telemetry = 'telemetry';
}
