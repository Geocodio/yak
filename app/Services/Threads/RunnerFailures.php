<?php

namespace App\Services\Threads;

use App\Models\TaskRun;
use Carbon\CarbonImmutable;

/**
 * Remembers the errors a turn's runner reported and words the failure of a turn whose runner kept
 * dying for a reason other than the sandbox running out of memory.
 *
 * @phpstan-type Failure array{category: string, summary: string, detail: string}
 */
class RunnerFailures
{
    private const REMEMBERED_ERRORS = 20;

    /** The runner error recorded when the sandbox's runner does not know the start line of an auto mode thread. */
    public const OUTDATED_RUNNER = "The sandbox holds an older version of Yak's runner";

    public function record(TaskRun $run, string $error): void
    {
        $errors = $run->runner_errors ?? [];
        $errors[] = ['at' => now()->toIso8601String(), 'error' => $error];

        $run->forceFill(['runner_errors' => array_slice($errors, -self::REMEMBERED_ERRORS)])->save();
    }

    /**
     * @return Failure
     */
    public function describe(TaskRun $run): array
    {
        $errors = $run->runner_errors ?? [];
        $restarts = (int) $run->getAttribute('restart_count');

        if ($errors === []) {
            return [
                'category' => 'runner_lost',
                'summary' => 'Claude Code stopped ' . self::times($restarts + 1) . ' without saying why; the sandbox did not run out of memory.',
                'detail' => "The runner exited without a result and without an error. Yak restarted it {$restarts} times.",
            ];
        }

        $labels = array_map(fn (array $entry): string => preg_match('/signal (\w+)/', $entry['error'], $match) ? $match[1] : $entry['error'], $errors);
        $counts = array_count_values($labels);
        arsort($counts);
        $label = (string) array_key_first($counts);
        $isSignal = preg_match('/^SIG[A-Z0-9]+$/', $label) === 1;
        $seconds = max(1, (int) CarbonImmutable::parse($errors[0]['at'])->diffInSeconds(CarbonImmutable::parse($errors[array_key_last($errors)]['at']), true));

        if ($label === RunnerRecovery::REFUSED_CREDENTIALS) {
            return [
                'category' => 'proxy_rejected',
                'summary' => 'Claude refused the credentials Yak gave this thread, also after Yak restarted it with fresh ones.',
                'detail' => implode("\n", array_map(fn (array $entry): string => $entry['at'] . ' ' . $entry['error'], $errors)),
            ];
        }

        if ($label === self::OUTDATED_RUNNER) {
            return [
                'category' => 'runner_outdated',
                'summary' => 'The sandbox still runs an older version of Yak, probably for a sub-thread that is still working. Try again when it is done.',
                'detail' => implode("\n", array_map(fn (array $entry): string => $entry['at'] . ' ' . $entry['error'], $errors)),
            ];
        }

        $what = $isSignal ? "Claude Code was stopped by {$label}" : "Claude Code reported \"{$label}\"";

        return [
            'category' => $isSignal ? 'runner_' . strtolower($label) : 'runner_error',
            'summary' => "{$what} " . self::times($counts[$label]) . ' in ' . self::duration($seconds) . '; the sandbox did not run out of memory.',
            'detail' => implode("\n", array_map(fn (array $entry): string => $entry['at'] . ' ' . $entry['error'], $errors)),
        ];
    }

    private static function times(int $count): string
    {
        return $count === 1 ? 'once' : "{$count} times";
    }

    private static function duration(int $seconds): string
    {
        return $seconds < 120 ? "{$seconds} seconds" : round($seconds / 60) . ' minutes';
    }
}
