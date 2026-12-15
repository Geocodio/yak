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

    public function send(User $admin, User $asker, string $repository, string $url): void
    {
        if ($admin->routeNotificationForWebPush()->isEmpty() && $admin->routeNotificationForApns()->isEmpty()) {
            return;
        }

        try {
            $admin->notify(new ThreadPushNotification($this->payloads->forRepositoryRequest($asker->name, $repository, $url)));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
