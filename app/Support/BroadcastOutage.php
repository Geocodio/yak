<?php

namespace App\Support;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Each deploy replaces the web container, which runs Reverb, while the workers keep sending live updates. Those fail for
 * the minutes the container takes to start, and browsers catch up over HTTP. Only a longer outage is worth a report.
 */
class BroadcastOutage
{
    private const int QUIET_SECONDS = 300;

    private const string CACHE_KEY = 'broadcast-unreachable-since';

    /**
     * Whether the exception says that Reverb cannot be reached, and it became unreachable only just now. An answer from
     * Reverb itself, such as a refused key, is never part of a restart. Five minutes without a failure end an outage.
     */
    public static function isBrief(Throwable $exception): bool
    {
        // nginx answers 502 while it is up and Reverb is not.
        if (! $exception instanceof BroadcastException || ! Str::contains($exception->getMessage(), ['cURL error ', '502 Bad Gateway'])) {
            return false;
        }

        // Without a cache nothing tells how long the outage lasts, so it is reported.
        return rescue(function (): bool {
            $since = (int) Cache::get(self::CACHE_KEY, now()->getTimestamp());
            Cache::put(self::CACHE_KEY, $since, self::QUIET_SECONDS);

            return now()->getTimestamp() - $since < self::QUIET_SECONDS;
        }, false, false);
    }
}
