<?php

namespace App\Jobs\Settings;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\PushDevice;
use App\Services\Push\PushTestNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * Sends the test notification of one browser device and reports whether the push service accepted it.
 */
class SendPushTestJob implements ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public readonly int $pushDeviceId, public readonly int $actionRunId)
    {
        $this->onQueue('default');
    }

    public static function runKind(PushDevice $device): string
    {
        return "push.test:{$device->id}";
    }

    public function handle(): void
    {
        $run = $this->pendingRun();

        if ($run === null) {
            return;
        }

        $device = PushDevice::query()->find($this->pushDeviceId);

        if ($device === null) {
            $run->fail('The device was removed.');

            return;
        }

        $run->heartbeat('Sending the test notification…');
        Notification::route('WebPush', $device->newCollection([$device]))->notify(new PushTestNotification);

        $isDelivered = PushDevice::query()->whereKey($device->id)->value('last_error') === null
            && PushDevice::query()->whereKey($device->id)->exists();

        $isDelivered ? $run->succeed() : $run->fail('The push service did not accept the test notification.');
    }
}
