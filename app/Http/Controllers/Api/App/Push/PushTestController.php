<?php

namespace App\Http\Controllers\Api\App\Push;

use App\Enums\PushTokenKind;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Jobs\Push\SendApnsTestJob;
use App\Models\DevicePushToken;
use App\Services\Push\Apns\ApnsConfig;
use App\Services\Push\Apns\PushRefusals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushTestController extends Controller
{
    /**
     * Queues one test alert to this device's alert token; the push arriving is the confirmation. No toggle or presence check applies.
     */
    public function __invoke(Request $request, ApnsConfig $config): JsonResponse
    {
        $device = AuthenticateDevice::device($request);

        if (! $config->isConfigured()) {
            throw PushRefusals::unavailable();
        }

        $token = DevicePushToken::query()
            ->where('device_id', $device->id)
            ->where('kind', PushTokenKind::Alert->value)
            ->first() ?? throw PushRefusals::noToken();

        SendApnsTestJob::dispatch($token->id);

        return response()->json(['status' => 'queued'], 202);
    }
}
