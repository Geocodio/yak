<?php

namespace App\Http\Controllers\Api\App;

use App\Enums\DeviceKind;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Requests\Api\App\BroadcastAuthRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Broadcast;

/**
 * Signs a socket subscription for the device token of a phone or a Mac. A hidden or
 * missing thread is refused with 403, the answer the Pusher protocol expects.
 */
class BroadcastAuthController extends Controller
{
    public function __invoke(BroadcastAuthRequest $request): JsonResponse
    {
        $connection = config('broadcasting.default');

        $isConfigured = in_array($connection, ['reverb', 'pusher'], true)
            && filled(config("broadcasting.connections.{$connection}.key"))
            && filled(config("broadcasting.connections.{$connection}.secret"));

        if (! $isConfigured) {
            throw new ThreadActionRefused('unavailable', 'Live updates are off on this Yak. The app refreshes by polling.', [], 503);
        }

        if (str_starts_with($request->validated('channel_name'), 'private-desktop.') && AuthenticateDevice::device($request)->kind !== DeviceKind::Mac) {
            throw new ThreadActionRefused('wrong_device_kind', 'The desktop channel is only for a Mac.', [], 403);
        }

        $signed = Broadcast::auth($request);

        return $signed instanceof JsonResponse ? $signed : response()->json($signed);
    }
}
