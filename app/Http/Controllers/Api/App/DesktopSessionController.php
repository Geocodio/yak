<?php

namespace App\Http\Controllers\Api\App;

use App\Enums\SessionCodePurpose;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Requests\Api\App\DesktopSessionRequest;
use App\Services\Devices\SessionCodes;
use App\Support\AppEmbedAudit;
use App\Support\DesktopPaths;
use Illuminate\Http\JsonResponse;

/**
 * Mints the single-use code that the web view of a Mac or a phone trades for a full web session (POST /desktop/session).
 * Only a hash of the code is stored, and the code never reaches a log.
 */
class DesktopSessionController extends Controller
{
    public function __invoke(DesktopSessionRequest $request, SessionCodes $sessionCodes): JsonResponse
    {
        $device = AuthenticateDevice::device($request);
        $path = $request->desktopPath();
        ['code' => $code, 'expiresAt' => $expiresAt] = $sessionCodes->mint($device, SessionCodePurpose::Desktop, $request->getHost(), $path);

        AppEmbedAudit::log('desktop_session.minted', $request, ['device_id' => $device->id, 'user_id' => $device->user_id, 'path' => DesktopPaths::withoutQuery($path)]);

        return response()->json([
            'redeemUrl' => $request->getSchemeAndHttpHost() . route('desktop.session', [], false),
            'code' => $code,
            'expiresAt' => $expiresAt->toIso8601String(),
        ], 201)->header('Cache-Control', 'no-store');
    }
}
