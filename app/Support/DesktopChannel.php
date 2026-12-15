<?php

namespace App\Support;

use App\Models\Device;

/**
 * The private channel one Mac listens on for desktop notifications. It is per device, so removing a Mac ends what it hears.
 */
final class DesktopChannel
{
    public static function nameFor(Device $device): string
    {
        return 'desktop.' . $device->id;
    }

    public static function privateNameFor(Device $device): string
    {
        return 'private-' . self::nameFor($device);
    }
}
