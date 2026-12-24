<?php

namespace App\Http\Middleware;

use App\Support\AppEmbedAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses what hands out access that would outlive the device's removal when the web session came from the token of a Mac or a phone: a new
 * device, SSH key, push registration, sender address, linked GitHub account or call address of an automation, and a changed sign-in email.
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
            self::refuse($request);
        }

        return $next($request);
    }

    /**
     * Writes the audit line and answers 403.
     */
    public static function refuse(Request $request): never
    {
        AppEmbedAudit::log('desktop_session.action_refused', $request, ['route' => $request->route()?->getName()]);

        abort(403, self::MESSAGE);
    }
}
