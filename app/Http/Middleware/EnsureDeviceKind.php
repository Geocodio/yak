<?php

namespace App\Http\Middleware;

use App\Enums\DeviceKind;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits an app route to one kind of device. Runs after AuthenticateDevice, which has already admitted the device.
 */
class EnsureDeviceKind
{
    public function handle(Request $request, Closure $next, string $kind): Response
    {
        $device = AuthenticateDevice::device($request);

        if ($device->kind === DeviceKind::from($kind)) {
            return $next($request);
        }

        return response()->json([
            'error' => 'wrong_device_kind',
            'message' => "This is not available on a {$device->kind->noun()}.",
        ], 403);
    }
}
