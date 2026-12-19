<?php

namespace App\Services;

use App\Console\Commands\ResumeAfterDeployCommand;
use App\Jobs\Middleware\PausesDuringDrain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * What the deploy drain looks like from the rest of the app: whether Yak is updating, since when, and how long the
 * silence of work that the update held back is forgiven once Yak is back.
 */
final class DeployDrain
{
    public const STARTED_AT_KEY = 'yak:draining_started_at';

    /** After an update, work that was held back gets this long to speak up before a sweep calls it lost. */
    public const GRACE_MINUTES = 15;

    public static function isDraining(): bool
    {
        return Cache::has(PausesDuringDrain::CACHE_KEY);
    }

    /**
     * Every agent job waits, thread work included. Any flag value other than `one-shots` holds everything, as the
     * jobs' own middleware reads it.
     */
    public static function holdsEverything(): bool
    {
        $phase = Cache::get(PausesDuringDrain::CACHE_KEY);

        return $phase !== null && $phase !== PausesDuringDrain::ONE_SHOTS;
    }

    /**
     * Null unless a drain is running now: a drain that died leaves its start time behind, and the flag is what expires.
     */
    public static function startedAt(): ?CarbonImmutable
    {
        $startedAt = Cache::get(self::STARTED_AT_KEY);

        return self::isDraining() && $startedAt !== null ? CarbonImmutable::createFromTimestamp((int) $startedAt) : null;
    }

    /**
     * What the update strip of a page needs; null when Yak is not updating.
     *
     * @return array{startedAt: string}|null
     */
    public static function forPage(): ?array
    {
        $startedAt = self::startedAt();

        return $startedAt === null ? null : ['startedAt' => $startedAt->toIso8601String()];
    }

    public static function markStarted(): void
    {
        if (! self::isDraining()) {
            Cache::forever(self::STARTED_AT_KEY, now()->getTimestamp());
        }
    }

    public static function resumedAt(): ?CarbonImmutable
    {
        $resumedAt = Cache::get(ResumeAfterDeployCommand::RESUMED_AT_KEY);

        return $resumedAt === null ? null : CarbonImmutable::createFromTimestamp((int) $resumedAt);
    }

    /**
     * A pending job or silent task is held, not lost, while Yak updates and for a while after.
     */
    public static function isHoldingWork(): bool
    {
        return self::isDraining() || self::isInGrace();
    }

    public static function isInGrace(): bool
    {
        return self::resumedAt()?->gt(now()->subMinutes(self::GRACE_MINUTES)) === true;
    }
}
