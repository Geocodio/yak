<?php

namespace App\Services\Threads\Repos;

use App\DataTransferObjects\TaskStop;
use App\Enums\ThreadBlockReason;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\YakTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Where a repository's setup stands, in words the start screen, a waiting thread
 * and the teleport CLI can show: the status, the newest step the setup task has
 * logged that has a friendly name, and why the last setup failed.
 */
final class RepositorySetupProgress
{
    /** @var array<string, string> log message prefix => step label */
    private const array STEPS = [
        'Picked up by worker' => 'Starting a sandbox',
        'Sandbox created' => 'Sandbox started',
        'Cloning ' => 'Cloning the repository',
        'Starting Claude agent' => 'Reading the repository and preparing its setup',
    ];

    /**
     * @return array{status: 'pending'|'running'|'ready'|'failed', step: ?string, failure: ?string}
     */
    public static function for(Repository $repository): array
    {
        $status = match ($repository->setup_status) {
            'running' => 'running',
            'ready' => 'ready',
            'failed' => 'failed',
            default => 'pending',
        };

        return [
            'status' => $status,
            'step' => $status === 'running' ? self::step($repository) : null,
            'failure' => self::failureReason($repository),
        ];
    }

    /**
     * Why a thread of this repository waits for its setup, for the thread notice and the teleport CLI.
     */
    public static function waitingNotice(?Repository $repository, string $repo): string
    {
        $failure = $repository === null ? null : self::failureReason($repository);

        if ($repository === null || $failure === null) {
            return "Yak is still setting up {$repo}. This thread starts by itself as soon as setup finishes, and your description is saved.";
        }

        $next = self::usageLimitResetsAt($repository) !== null || str_contains($failure, 'usage limit')
            ? 'Yak continues when the setup has run.'
            : 'Open the failed setup run to see why. Yak continues when the setup has run.';

        return "Yak can't set up a sandbox for this thread yet. The repository's sandbox needs a fresh setup, and {$failure}. {$next}";
    }

    /** The block of a thread that waits on this repository: its setup failed, or it waits for the setup to run. */
    public static function blockReason(Repository $repository): ThreadBlockReason
    {
        return $repository->setup_status === 'failed' ? ThreadBlockReason::RepositorySetupFailed : ThreadBlockReason::WaitingForRepository;
    }

    /**
     * Why the last setup failed, as a clause: "the setup can't run right now because ..." or "the last setup failed: ...".
     * Null unless the setup failed.
     */
    public static function failureReason(Repository $repository): ?string
    {
        if ($repository->setup_status !== 'failed') {
            return null;
        }

        $task = self::failedSetupTask($repository);

        $resetTime = TaskStop::usageLimitResetTime($task?->stop_summary);

        $resetDay = TaskStop::usageLimitResetDay($task?->stop_summary);

        if ($resetTime !== null || str_contains((string) $task?->error_log, 'usage limit')) {
            return "the setup can't run right now because the Claude account hit its usage limit" . ($resetTime === null ? '' : " (resets {$resetTime} UTC" . ($resetDay === null ? '' : " on {$resetDay}") . ')');
        }

        $error = trim((string) strtok((string) $task?->error_log, "\n"));

        return $error === '' ? 'the last setup failed' : 'the last setup failed: ' . rtrim(Str::limit($error, 200), '.');
    }

    /**
     * When the usage limit that stopped the last setup resets: the reset time its stop names, on the day it stopped
     * or the next. Null unless the last setup failed on a usage limit with a reset time.
     */
    public static function usageLimitResetsAt(Repository $repository): ?CarbonImmutable
    {
        $task = $repository->setup_status === 'failed' ? self::failedSetupTask($repository) : null;
        $resetTime = TaskStop::usageLimitResetTime($task?->stop_summary);

        if ($task === null || $resetTime === null || $task->completed_at === null) {
            return null;
        }

        $resetDay = TaskStop::usageLimitResetDay($task->stop_summary);

        if ($resetDay !== null) {
            return CarbonImmutable::parse("{$resetDay} {$resetTime}", 'UTC');
        }

        $stoppedAt = $task->completed_at->utc();
        $resetsAt = $stoppedAt->setTimeFromTimeString($resetTime);

        return $resetsAt->lte($stoppedAt) ? $resetsAt->addDay() : $resetsAt;
    }

    private static function failedSetupTask(Repository $repository): ?YakTask
    {
        return $repository->setup_task_id === null ? null : YakTask::query()->withoutGlobalScopes()->find($repository->setup_task_id);
    }

    private static function step(Repository $repository): ?string
    {
        if ($repository->setup_task_id === null) {
            return null;
        }

        $messages = TaskLog::query()->where('yak_task_id', $repository->setup_task_id)->orderByDesc('id')->limit(20)->pluck('message');

        foreach ($messages as $message) {
            foreach (self::STEPS as $prefix => $label) {
                if (str_starts_with((string) $message, $prefix)) {
                    return $label;
                }
            }
        }

        return null;
    }
}
