<?php

namespace App\Jobs\Reviews\Concerns;

use App\DataTransferObjects\PreviewManifest;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\PreviewStartTooSlow;
use App\Models\ReviewCopy;
use App\Services\Reviews\App\ReviewCopyOutput;
use App\Services\Reviews\App\ReviewStartLimit;
use Illuminate\Support\Facades\Process;
use Throwable;

/** What the start of a copy and the build that it is made from have in common. */
trait StartsReviewSandbox
{
    /**
     * The code of the failure, and Yak's own sentence about it when the output alone does not say it.
     *
     * @return array{'start_failed'|'too_slow', string|null}
     */
    private function explain(ReviewCopy $copy, Throwable $exception, int $deadline): array
    {
        // The count of killed processes covers the whole life of the sandbox, so it says nothing about a start that ran into its limit.
        if (! $exception instanceof PreviewStartTooSlow && $this->ranOutOfMemory($copy)) {
            return ['start_failed', sprintf('A process was stopped because the copy ran out of memory. A copy has %s GB.', round((int) config('yak.review_app.memory_mb') / 1024, 1))];
        }

        $isProbe = $exception instanceof DeploymentStartTimeoutException && $exception->phase === 'health_probe';

        if (($exception instanceof PreviewStartTooSlow && $exception->isWholeStart) || ($isProbe && now()->getTimestamp() >= $deadline)) {
            $seconds = min((int) ($copy->review_state['allowed'] ?? 0), ReviewStartLimit::MAX_SECONDS);

            return ['too_slow', sprintf('Yak waits %s for a start of this repository. “%s” was still busy.', self::minutes($seconds), $this->busyStep($copy))];
        }

        if ($exception instanceof PreviewStartTooSlow) {
            return ['too_slow', sprintf('The recipe allows %s for “%s”. It was still busy.', self::minutes($exception->seconds), $this->busyStep($copy))];
        }

        if ($isProbe) {
            $manifest = PreviewManifest::fromArray($copy->preview_manifest);

            return ['start_failed', "The app did not answer at {$manifest->healthProbePath} within {$manifest->healthProbeTimeoutSeconds} seconds. The recipe sets this in health_probe_timeout_seconds."];
        }

        return ['start_failed', null];
    }

    /** The count of the whole sandbox, so it also has the processes of the containers inside it. */
    private function ranOutOfMemory(ReviewCopy $copy): bool
    {
        $events = rescue(fn (): string => Process::timeout(30)->run("incus exec {$copy->container_name} -- cat /sys/fs/cgroup/memory.events")->output(), '', report: false);

        return preg_match('/^oom_kill [1-9]/m', $events) === 1;
    }

    private function busyStep(ReviewCopy $copy): string
    {
        $progress = ReviewCopyOutput::progress($copy);

        return collect($progress['steps'])->firstWhere('key', $progress['step'])['label'] ?? 'The start';
    }

    private static function minutes(int $seconds): string
    {
        $minutes = max(1, (int) round($seconds / 60));

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }

    /** A sandbox that failed is in no place, so it may use no memory either. */
    private function stopFailed(ReviewCopy $copy): void
    {
        Process::timeout(60)->run("incus stop {$copy->container_name} --force 2>/dev/null");
    }

    /** One copy can never take the memory of the others, also when its app starts a worker per processor. */
    private function limit(ReviewCopy $copy): void
    {
        $workers = max(1, (int) config('yak.review_app.web_workers'));

        foreach ([
            'limits.memory=' . max(512, (int) config('yak.review_app.memory_mb')) . 'MiB',
            "environment.WEB_CONCURRENCY={$workers}",
            "environment.PHP_CLI_SERVER_WORKERS={$workers}",
            "environment.OCTANE_WORKERS={$workers}",
        ] as $setting) {
            Process::timeout(30)->run(['incus', 'config', 'set', $copy->container_name, $setting])->throw();
        }
    }
}
