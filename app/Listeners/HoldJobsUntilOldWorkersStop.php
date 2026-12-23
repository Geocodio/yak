<?php

namespace App\Listeners;

use Illuminate\Queue\Events\Looping;

/**
 * Keeps the workers of a new release from taking jobs while those of the release before still take them. A job that a new
 * worker queued could have a class the old release does not know, and it would fail there for good. docker/entrypoint.sh
 * makes the file in a new worker container, and the deploy removes it once it has told the old workers to stop.
 */
class HoldJobsUntilOldWorkersStop
{
    /** A deploy that died never removes the file. Longer than a deploy waits for the new workers to start. */
    private const int LIMIT_SECONDS = 900;

    /**
     * @return false|null false makes the worker wait and ask again; null leaves it to run
     */
    public function handle(Looping $event): ?bool
    {
        $file = (string) config('yak.hold_jobs_file');
        // A worker runs for days, and PHP remembers what it once read of a file.
        clearstatcache(true, $file);
        $heldSince = is_file($file) ? filemtime($file) : false;

        return $heldSince !== false && $heldSince > time() - self::LIMIT_SECONDS ? false : null;
    }
}
