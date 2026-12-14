<?php

namespace App\Http\Controllers\Api\App;

use App\Enums\SessionCodePurpose;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Requests\Api\App\WebSessionRequest;
use App\Services\Devices\SessionCodes;
use App\Support\AppEmbedAudit;
use Illuminate\Http\JsonResponse;

/**
 * Mints the single-use code that the embedded web view trades for a restricted session (POST /app/embed/session).
 * Only a hash of the code is stored, and the code never reaches a log.
 */
class WebSessionController extends Controller
{
    public const CODE_PREFIX = 'yakweb_';

    public const CODE_TTL_SECONDS = SessionCodes::TTL_SECONDS;

    public static function cacheKey(string $code): string
    {
        return SessionCodes::cacheKey(SessionCodePurpose::Embed, $code);
    }

    public function __invoke(WebSessionRequest $request, SessionCodes $sessionCodes): JsonResponse
    {
        $device = AuthenticateDevice::device($request);
        $path = $request->embedPath();
        ['code' => $code, 'expiresAt' => $expiresAt] = $sessionCodes->mint($device, SessionCodePurpose::Embed, $request->getHost(), $path);

        AppEmbedAudit::log('app_embed.minted', $request, ['device_id' => $device->id, 'user_id' => $device->user_id, 'path' => $path]);

        return response()->json([
            'redeemUrl' => $request->getSchemeAndHttpHost() . route('app.embed.session', [], false),
            'code' => $code,
            'expiresAt' => $expiresAt->toIso8601String(),
        ], 201)->header('Cache-Control', 'no-store');
    }
}
