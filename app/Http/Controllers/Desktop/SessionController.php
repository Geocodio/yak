<?php

namespace App\Http\Controllers\Desktop;

use App\Enums\SessionCodePurpose;
use App\Http\Controllers\Controller;
use App\Services\Devices\SessionCodes;
use App\Support\AppEmbedAudit;
use App\Support\DesktopPaths;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Trades the hand-off code of a Mac or a phone for a full web session in its web view.
 *
 * Every refusal is the same plain 403; the reason goes to the log only. The session belongs to the device
 * (the `desktop_session` key, checked by the DesktopSession middleware), and no remember cookie is set.
 */
class SessionController extends Controller
{
    private const FAILURES_PER_MINUTE = 10;

    public function __construct(private readonly SessionCodes $sessionCodes) {}

    public function __invoke(Request $request): SymfonyResponse
    {
        $failureKey = 'desktop-session-failures:' . $request->ip();

        // The code is checked first, so the failure counter never refuses a valid code. The route throttle (30 a minute per address) still
        // counts every request, valid or not.
        $result = $this->redeem($request);

        if (is_string($result)) {
            $isLimited = RateLimiter::tooManyAttempts($failureKey, self::FAILURES_PER_MINUTE);
            RateLimiter::hit($failureKey);
            AppEmbedAudit::log('desktop_session.refused', $request, ['reason' => $result]);

            return $isLimited ? $this->plain(429, 'Too Many Attempts.') : $this->plain(403, 'Forbidden.');
        }

        return $result;
    }

    /**
     * The 303 for a redeemed code, or the reason it was refused.
     */
    private function redeem(Request $request): SymfonyResponse|string
    {
        $redeemed = $this->sessionCodes->redeem($request, SessionCodePurpose::Desktop);

        if (is_string($redeemed)) {
            return $redeemed;
        }

        ['device' => $device, 'user' => $user, 'path' => $path] = $redeemed;

        if (! DesktopPaths::isAllowed($path)) {
            return 'path';
        }

        $request->session()->invalidate();
        Cookie::queue(Cookie::forget(Auth::guard('web')->getRecallerName()));
        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();
        $request->session()->put('desktop_session', ['device_id' => $device->id]);

        AppEmbedAudit::log('desktop_session.redeemed', $request, ['device_id' => $device->id, 'user_id' => $user->id, 'path' => DesktopPaths::withoutQuery($path)]);

        return redirect($path, 303)->header('Cache-Control', 'no-store');
    }

    private function plain(int $status, string $body): Response
    {
        return response($body, $status, ['Cache-Control' => 'no-store', 'Content-Type' => 'text/plain']);
    }
}
