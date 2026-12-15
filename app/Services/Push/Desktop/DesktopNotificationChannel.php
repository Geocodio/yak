<?php

namespace App\Services\Push\Desktop;

use App\Jobs\Push\SendDesktopNotificationJob;
use App\Models\User;
use App\Services\Push\ThreadPushNotification;

/**
 * The notification channel for Macs: one queued send per person, which broadcasts to each of their Macs. Recipients, toggles and presence are decided before a notification is built, so nothing here filters.
 */
final class DesktopNotificationChannel
{
    public function send(User $notifiable, ThreadPushNotification $notification): void
    {
        SendDesktopNotificationJob::dispatch($notifiable->id, $notification->payload);
    }
}
