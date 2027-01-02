<?php

namespace App\Jobs\Push;

use App\Models\DevicePushToken;
use App\Services\Push\Apns\ApnsClient;
use App\Services\Push\Apns\ApnsPayloads;
use App\Services\Push\Apns\ApnsTokenFailures;
use App\Services\Threads\NeedsYouCount;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * The test alert behind the iPhone app's "Send a test notification": the push itself arriving is the
 * confirmation. A token Apple rejects is recorded so the device stops receiving to it.
 */
class SendApnsTestJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public readonly int $pushTokenId)
    {
        $this->onQueue('default');
    }

    public function handle(ApnsClient $client, ApnsPayloads $payloads, ApnsTokenFailures $failures): void
    {
        $token = DevicePushToken::query()->deliverable()->find($this->pushTokenId);

        $user = $token?->device?->user;

        if ($token === null || $user === null) {
            return;
        }

        $push = [
            'title' => 'Yak test',
            'body' => 'Notifications work on this device.',
            'url' => '/settings/notifications',
            'tag' => 'test-push',
            'event' => 'test',
            'kind' => 'account',
            'id' => null,
        ];

        $response = $client->sendAlert(
            $token->token,
            $payloads->alert($push, NeedsYouCount::for($user)),
            ApnsPayloads::collapseId($push['tag']),
        );
        $failures->record($token, $response);

        if (! $response->isSuccess()) {
            Log::warning('Apns test push was not accepted', ['status' => $response->status, 'reason' => $response->reason]);
        }
    }
}
