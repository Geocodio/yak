<?php

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/../Browser/RealtimeReverb.php';

/**
 * Runs the body with Reverb up, and stops it afterwards.
 *
 * @param  Closure(): void  $body
 */
function withReverbBundle(Closure $body): void
{
    if (! realtimeBundleIsBuilt()) {
        test()->markTestSkipped('The frontend bundle was not built with the realtime E2E variables (see tests/Browser/RealtimeReverb.php).');
    }

    useThrowawayRedis();
    $reverb = useRealtimeReverb();

    try {
        $body();
    } finally {
        proc_terminate($reverb);
        stopThrowawayRedis();
    }
}
