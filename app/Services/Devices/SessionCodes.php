<?php

namespace App\Services\Devices;

use App\Enums\SessionCodePurpose;
use App\Models\Device;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Single-use codes that a device trades for a web session. Only a hash of a code is stored, a code is bound to the
 * host and the device, works once for 60 seconds, and never reaches a log. A code of one purpose is useless for the other.
 */
class SessionCodes
{
    public const TTL_SECONDS = 60;

    public static function cacheKey(SessionCodePurpose $purpose, string $code): string
    {
        return $purpose->cacheKeyPrefix() . hash('sha256', $code);
    }

    /**
     * @return array{code: string, expiresAt: CarbonImmutable}
     */
    public function mint(Device $device, SessionCodePurpose $purpose, string $host, string $path): array
    {
        $code = $purpose->prefix() . Str::random(48);
        $expiresAt = CarbonImmutable::now()->addSeconds(self::TTL_SECONDS);

        Cache::put(self::cacheKey($purpose, $code), [
            'device_id' => $device->id,
            'user_id' => $device->user_id,
            'host' => $host,
            'path' => $path,
        ], $expiresAt);

        return ['code' => $code, 'expiresAt' => $expiresAt];
    }

    /**
     * The device, the person and the bound path of a valid code, or the reason it was refused. The caller checks the path.
     *
     * @return array{device: Device, user: User, path: string}|string
     */
    public function redeem(Request $request, SessionCodePurpose $purpose): array|string
    {
        if (! Str::contains((string) $request->userAgent(), $purpose->userAgentMarks())) {
            return 'agent';
        }

        if (! in_array($request->header('Sec-Fetch-Site'), [null, 'none', 'same-origin'], true)) {
            return 'site';
        }

        // The body only: a code in the query string is never read.
        $code = $request->request->get('code');

        // The prefix is checked before the code is marked used, so a code of the other purpose is refused without being burned.
        if (! is_string($code) || preg_match('/^' . $purpose->prefix() . '[A-Za-z0-9]{48}$/D', $code) !== 1) {
            return 'malformed';
        }

        $key = self::cacheKey($purpose, $code);

        // Cache::add is atomic: only the first redemption of a code wins, whether or not it then passes the checks.
        if (! Cache::add($key . ':used', 1, 2 * self::TTL_SECONDS)) {
            return 'replayed';
        }

        $payload = Cache::pull($key);

        if (! is_array($payload) || ! is_int($payload['device_id'] ?? null) || ! is_int($payload['user_id'] ?? null) || ! is_string($payload['host'] ?? null) || ! is_string($payload['path'] ?? null)) {
            return 'expired';
        }

        if ($payload['host'] !== $request->getHost()) {
            return 'host';
        }

        $device = Device::query()->find($payload['device_id']);

        if (! $device instanceof Device || ! $purpose->admits($device->kind) || $device->isRevoked()) {
            return 'revoked';
        }

        $user = User::query()->find($payload['user_id']);

        if (! $user instanceof User || $device->user_id !== $user->id) {
            return 'user';
        }

        return ['device' => $device, 'user' => $user, 'path' => $payload['path']];
    }
}
