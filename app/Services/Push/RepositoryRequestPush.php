<?php

namespace App\Services\Push;

use App\Models\User;
use Throwable;

/**
 * Tells an admin that a member asked for a repository to be connected. No toggle and no presence check; only the
 * per-device switch applies.
 */
class RepositoryRequestPush
{
    public function __construct(private readonly PushPayloadFactory $payloads) {}

    /**
     * Whether the admin got a notification: false for an admin without a device, or when sending failed.
     */
    public function send(User $admin, User $asker, string $repository, string $url): bool
    {
        if ($admin->routeNotificationForWebPush()->isEmpty() && $admin->routeNotificationForApns()->isEmpty()) {
            return false;
        }

        try {
            $admin->notify(new ThreadPushNotification($this->payloads->forRepositoryRequest($asker->name, $repository, $url)));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
