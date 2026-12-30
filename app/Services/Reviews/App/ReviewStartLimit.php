<?php

namespace App\Services\Reviews\App;

use App\DataTransferObjects\PreviewManifest;

/** How long the start of a copy may take. The job, its lock and the sweep all follow from these numbers. */
final class ReviewStartLimit
{
    /** The job of a start. The worker stops every job at 3600 seconds. */
    public const int JOB_SECONDS = 3480;

    /** Longer than the job, so a start never runs next to a start that was cut off and may still run. */
    public const int LOCK_SECONDS = self::JOB_SECONDS + 60;

    /** The sweep calls a start lost only when its lock is gone. */
    public const int LOST_SECONDS = self::LOCK_SECONDS + 300;

    /**
     * The longest time Yak waits for the app. The job keeps the rest for the case, whose save and prepare commands may
     * each take `case_timeout_seconds`, and to stop the sandbox and write what happened.
     */
    public const int MAX_SECONDS = self::JOB_SECONDS - 600;

    /** Room for the copy of the sandbox and for the case. */
    private const int ROOM_SECONDS = 300;

    /** Starts that run at once. Their workers also start turns and reviews, so they never hold all eight. */
    public const int STARTS_AT_ONCE = 4;

    /** What the recipe allows, also when that is more than Yak waits. A wake does not build. */
    public static function allowed(PreviewManifest $manifest, bool $isWake): int
    {
        return ($manifest->coldStart === '' ? 0 : $manifest->coldStartTimeoutSeconds)
            + ($isWake ? 0 : $manifest->checkoutRefreshTimeoutSeconds)
            + $manifest->healthProbeTimeoutSeconds
            + self::ROOM_SECONDS;
    }
}
