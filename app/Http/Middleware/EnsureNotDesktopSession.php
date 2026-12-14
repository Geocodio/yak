<?php

namespace App\Http\Middleware;

use App\Support\AppEmbedAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses what hands out access that would outlive the Mac's removal (a new device, key or push registration)
 * when the web session came from a Mac token.
 */
class EnsureNotDesktopSession
{
    public const MESSAGE = 'Use your browser for this. The Yak app cannot add devices, keys or accounts.';

    public static function isDesktopSession(Request $request): bool
    {
        return $request->hasSession() && $request->session()->has('desktop_session');
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::isDesktopSession($request)) {
            AppEmbedAudit::log('desktop_session.refused', $request, ['route' => $request->route()?->getName()]);

            abort(403, self::MESSAGE);
        }

        return $next($request);
    }
}
