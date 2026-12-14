<?php

namespace App\Http\Middleware;

use App\Enums\DeviceKind;
use App\Models\Device;
use App\Services\Devices\DeviceTokens;
use App\Support\ClientApi;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a CLI or app request by its bearer device token (the route names the kind of device it admits), for this request only (no session, no cookie).
 */
class AuthenticateDevice
{
    public const FAILED_CHECKS_PER_MINUTE = 60;

    public function __construct(private DeviceTokens $deviceTokens, private ThrottleRequests $throttle) {}

    public static function device(Request $request): Device
    {
        /** @var Device */
        return $request->attributes->get('device');
    }

    public function handle(Request $request, Closure $next, string ...$kinds): Response
    {
        $expectedKinds = $kinds === [] ? [DeviceKind::Computer] : array_map(DeviceKind::from(...), $kinds);
        $expectedNouns = implode(' or ', array_map(fn (DeviceKind $kind): string => $kind->noun(), $expectedKinds));
        $isAppRoute = $expectedKinds[0]->usesApp();
        $notRecognized = $isAppRoute ? 'This device token is not recognized. Pair this device with Yak again.' : 'This device token is not recognized. Run yak login.';
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return $this->reject('unauthenticated', ClientApi::unauthenticatedMessage($isAppRoute ? 'app' : 'cli'));
        }

        $device = $this->deviceTokens->resolve($token);

        if ($device === null || ! in_array($device->kind, $expectedKinds, true)) {
            return $this->fail($request, 'invalid_token', $device === null ? $notRecognized : ($isAppRoute ? "This token does not belong to a {$expectedNouns}. Pair this device with Yak again." : 'This token does not belong to a computer. Run yak login.'));
        }

        if ($device->isRevoked()) {
            return $this->fail($request, 'device_revoked', match ($device->kind) {
                DeviceKind::Mac => 'This Mac was removed in Yak. Sign in again in the Yak app.',
                DeviceKind::Phone => 'This phone was removed in Yak. Pair it with Yak again.',
                DeviceKind::Computer => 'This computer was removed in Yak. Run yak login to connect it again.',
            });
        }

        $user = $device->user;

        if ($user === null) {
            return $this->fail($request, 'invalid_token', $notRecognized);
        }

        if ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subSeconds(60))) {
            $appVersion = $isAppRoute ? $this->appVersion($request) : null;
            $device->forceFill(['last_seen_at' => now()] + ($appVersion !== null ? ['app_version' => $appVersion] : []))->saveQuietly();
        }

        $request->attributes->set('device', $device);
        $request->setUserResolver(fn () => $user);
        Auth::guard('web')->setUser($user);

        return $this->throttle->handle($request, $next, $isAppRoute ? 'app-device' : 'cli-device');
    }

    /**
     * The version from a `YakApp/<version> (...)` User-Agent, or null when the header is absent or malformed.
     */
    private function appVersion(Request $request): ?string
    {
        return preg_match('/^YakApp\/([0-9A-Za-z.+-]{1,32})(?:\s|$)/', (string) $request->userAgent(), $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Only a failed check touches the per-address limiter, so a valid token is never refused because of other clients on the same address.
     */
    private function fail(Request $request, string $error, string $message): Response
    {
        $failureKey = 'device-token-failures:' . $request->ip();

        if (RateLimiter::tooManyAttempts($failureKey, self::FAILED_CHECKS_PER_MINUTE)) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => RateLimiter::availableIn($failureKey)]);
        }

        RateLimiter::hit($failureKey);

        return $this->reject($error, $message);
    }

    private function reject(string $error, string $message): Response
    {
        return response()->json(['error' => $error, 'message' => $message], 401);
    }
}
