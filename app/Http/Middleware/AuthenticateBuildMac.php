<?php

namespace App\Http\Middleware;

use App\Models\BuildMac;
use App\Support\ClientApi;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a build Mac by its bearer token. A paused Mac passes: it still reports, ends its runs and deletes VMs.
 */
class AuthenticateBuildMac
{
    private const int FAILED_CHECKS_PER_MINUTE = 60;

    public function __construct(private ThrottleRequests $throttle) {}

    public static function mac(Request $request): BuildMac
    {
        /** @var BuildMac */
        return $request->attributes->get('mac');
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $mac = $token === '' ? null : BuildMac::query()->where('token_hash', BuildMac::hashToken($token))->first();

        if ($mac === null) {
            return $this->reject($request);
        }

        $request->attributes->set('mac', $mac);

        return $this->throttle->handle($request, $next, 'mac');
    }

    /** Only a failed check counts against the address, so a Mac is never refused because of others behind it. */
    private function reject(Request $request): Response
    {
        $failureKey = 'mac-token-failures:' . $request->ip();

        if (RateLimiter::tooManyAttempts($failureKey, self::FAILED_CHECKS_PER_MINUTE)) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => RateLimiter::availableIn($failureKey)]);
        }

        RateLimiter::hit($failureKey);

        return response()->json(['error' => 'unauthenticated', 'message' => ClientApi::unauthenticatedMessage('mac')], 401);
    }
}
