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
    needRealtimeBundle();
    useThrowawayRedis();
    $reverb = useRealtimeReverb();

    try {
        $body();
    } finally {
        proc_terminate($reverb);
        stopThrowawayRedis();
    }
}
