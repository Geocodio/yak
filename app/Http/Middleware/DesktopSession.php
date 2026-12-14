<?php

namespace App\Http\Middleware;

use App\Enums\DeviceKind;
use App\Models\Device;
use App\Models\User;
use App\Support\AppEmbedAudit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ties a Mac's web session to its device. A session that holds `desktop_session` lasts only while the Mac is signed in,
 * is a Mac, and belongs to the person the session is signed in as; otherwise the session ends and the request goes on as a guest.
 *
 * The session ends by forgetting the user and invalidating the session, never by logging out: a logout would rotate the
 * person's remember token and sign them out of their normal browser.
 */
class DesktopSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        if (! $session->has('desktop_session')) {
            return $next($request);
        }

        $guard = Auth::guard('web');
        $reason = $this->reasonToEnd($session->get('desktop_session'), $guard->user());

        if ($reason !== null) {
            // A remember cookie would sign the person in again later in this request, in a session nobody checks.
            $recaller = $guard->getRecallerName();
            $request->cookies->remove($recaller);
            Cookie::queue(Cookie::forget($recaller));
            $guard->forgetUser();
            $session->invalidate();
            AppEmbedAudit::log('desktop_session.ended', $request, ['reason' => $reason]);
        }

        return $next($request);
    }

    /**
     * Why this session must end, or null while the Mac and the person still back it.
     */
    private function reasonToEnd(mixed $desktop, ?User $user): ?string
    {
        if (! is_array($desktop) || ! is_int($desktop['device_id'] ?? null)) {
            return 'invalid';
        }

        $device = Device::query()->find($desktop['device_id']);

        if (! $device instanceof Device || $device->kind !== DeviceKind::Mac || $device->isRevoked()) {
            return 'revoked';
        }

        if (! $user instanceof User) {
            return 'user_gone';
        }

        return $device->user_id === $user->id ? null : 'user';
    }
}
