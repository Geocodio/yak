<?php

namespace App\Http\Controllers\AppEmbed;

use App\Enums\SessionCodePurpose;
use App\Http\Controllers\Controller;
use App\Services\Devices\SessionCodes;
use App\Support\AppEmbedAudit;
use App\Support\AppEmbedRoutes;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Trades a hand-off code for the restricted `app-embed` session of the phone's web view.
 *
 * Every refusal is the same plain 403; the reason goes to the log only. The web guard is never logged in
 * and no remember cookie is set.
 */
class SessionController extends Controller
{
    private const FAILURES_PER_MINUTE = 10;

    public function __construct(private readonly SessionCodes $sessionCodes) {}

    public function __invoke(Request $request): SymfonyResponse
    {
        $failureKey = 'app-embed-failures:' . $request->ip();

        // The code is checked first: a valid code is never refused by the failure counter, so bad codes from a shared
        // address cannot lock real phones out. Only failed redeems are counted, and past the limit they answer 429.
        $result = $this->redeem($request);

        if (is_string($result)) {
            $isLimited = RateLimiter::tooManyAttempts($failureKey, self::FAILURES_PER_MINUTE);
            RateLimiter::hit($failureKey);
            AppEmbedAudit::log('app_embed.refused', $request, ['reason' => $result]);

            return $isLimited ? $this->plain(429, 'Too Many Attempts.') : $this->plain(403, 'Forbidden.');
        }

        return $result;
    }

    /**
     * The 303 for a redeemed code, or the reason it was refused.
     */
    private function redeem(Request $request): SymfonyResponse|string
    {
        $redeemed = $this->sessionCodes->redeem($request, SessionCodePurpose::Embed);

        if (is_string($redeemed)) {
            return $redeemed;
        }

        ['device' => $device, 'user' => $user, 'path' => $path] = $redeemed;

        if (! AppEmbedRoutes::isEmbedPath($path)) {
            return 'path';
        }

        $request->session()->invalidate();
        Auth::guard('app-embed')->login($user, false);
        $request->session()->regenerate();
        $request->session()->put('app_embed', [
            'device_id' => $device->id,
            'expires_at' => now()->addHours(AppEmbedRoutes::SESSION_HOURS)->getTimestamp(),
        ]);

        AppEmbedAudit::log('app_embed.redeemed', $request, ['device_id' => $device->id, 'user_id' => $user->id, 'path' => $path]);

        return redirect($path, 303)->header('Cache-Control', 'no-store');
    }

    private function plain(int $status, string $body): Response
    {
        return response($body, $status, ['Cache-Control' => 'no-store', 'Content-Type' => 'text/plain']);
    }
}
