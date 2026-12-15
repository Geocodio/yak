<?php

namespace App\Services\Push\Desktop;

use App\Events\DesktopNotificationBroadcast;
use App\Models\User;
use App\Services\Push\ThreadPushNotification;
use App\Services\Threads\NeedsYouCount;
use Throwable;

/**
 * The notification channel for Macs: one broadcast per person on their private desktop channel. A failing broadcast is reported and never stops the other channels.
 */
final class DesktopNotificationChannel
{
    public function send(User $notifiable, ThreadPushNotification $notification): void
    {
        try {
            event(new DesktopNotificationBroadcast($notifiable, $notification->payload, NeedsYouCount::for($notifiable)));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
