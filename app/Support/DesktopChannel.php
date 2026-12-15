<?php

namespace App\Support;

use App\Models\User;

/**
 * The private channel a person's Macs listen on for desktop notifications.
 */
final class DesktopChannel
{
    public static function nameFor(User $user): string
    {
        return 'desktop.' . $user->id;
    }

    public static function privateNameFor(User $user): string
    {
        return 'private-' . self::nameFor($user);
    }
}
