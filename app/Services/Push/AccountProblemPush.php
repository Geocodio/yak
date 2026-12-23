<?php

namespace App\Services\Push;

use App\Models\ClaudeAccount;
use App\Models\User;
use Throwable;

/**
 * Tells an account's owner about a problem with it. No toggle and no
 * presence check; only the per-device switch applies.
 */
class AccountProblemPush
{
    public function __construct(private readonly PushPayloadFactory $payloads) {}

    /**
     * @param  list<User>|null  $people  who hears it; null for the owner alone, so nobody for a shared account
     */
    public function send(ClaudeAccount $account, string $problem, ?array $people = null): void
    {
        foreach ($people ?? array_filter([$account->owner]) as $person) {
            if ($person->routeNotificationForWebPush()->isEmpty() && $person->routeNotificationForApns()->isEmpty() && ! $person->hasMacDevice()) {
                continue;
            }

            try {
                $person->notify(new ThreadPushNotification($this->payloads->forAccount($account, $problem)));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
