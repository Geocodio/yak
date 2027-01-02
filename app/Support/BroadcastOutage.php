<?php

namespace App\Support;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells a deploy from an outage of Reverb. A deploy replaces the web container, which Reverb runs in, so for a minute or
 * two the workers cannot reach it. Browsers catch up over HTTP, so only an outage that lasts longer needs a person.
 */
class BroadcastOutage
{
    private const string CACHE_KEY = 'broadcast-unreachable-since';

    private const int REPORT_AFTER_SECONDS = 300;

    /** Failures further apart than this belong to separate outages. */
    private const int QUIET_SECONDS = 180;

    /**
     * Whether the exception says that Reverb cannot be reached, and it has not been away for longer than a deploy takes.
     */
    public static function isBrief(Throwable $exception): bool
    {
        // cURL 6, 7 and 28: no such host, connection refused, timed out. nginx answers 502 while Reverb still starts.
        if (! $exception instanceof BroadcastException || preg_match('/cURL error (6|7|28):|502 Bad Gateway/', $exception->getMessage()) !== 1) {
            return false;
        }

        return rescue(function (): bool {
            $now = now()->getTimestamp();
            $unreachableSince = (int) Cache::get(self::CACHE_KEY, $now);
            Cache::put(self::CACHE_KEY, $unreachableSince, self::QUIET_SECONDS);

            return $now - $unreachableSince < self::REPORT_AFTER_SECONDS;
        }, rescue: false, report: false);
    }
}
