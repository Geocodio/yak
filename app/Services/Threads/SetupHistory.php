<?php

namespace App\Services\Threads;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\YakTask;
use Illuminate\Support\Str;

/**
 * What earlier setups of a repository did, handed to the next setup agent as a head start:
 * the report and the commands that succeeded in the last successful setup, and why setups failed since.
 * Only failures of the setup itself count; an account, sandbox or worker failure says
 * nothing about the repository.
 */
class SetupHistory
{
    private const int REPORT_LIMIT_BYTES = 12000;

    private const int MAX_FAILURES = 3;

    private const int MAX_COMMANDS = 40;

    private const int COMMAND_LIMIT_BYTES = 600;

    /** Setup failures that come from the repository, by the prefix SetupYakJob gives them. */
    private const array REPOSITORY_FAILURE_PREFIXES = ['Setup could not finish:', '.yak/setup.sh failed'];

    /**
     * @return array{report: ?string, steps: list<string>, failures: list<string>}|null
     */
    public function before(Repository $repository, YakTask $current): ?array
    {
        $setups = YakTask::withoutGlobalScopes()
            ->where('repo', $repository->slug)
            ->where('mode', TaskMode::Setup)
            ->where('id', '!=', $current->id);

        $lastSuccess = (clone $setups)->where('status', TaskStatus::Success)->latest('id')->first();

        $failures = (clone $setups)
            ->where('status', TaskStatus::Failed)
            ->where('id', '>', $lastSuccess->id ?? 0)
            ->latest('id')
            ->pluck('error_log')
            ->filter(fn (?string $error): bool => Str::startsWith((string) $error, self::REPOSITORY_FAILURE_PREFIXES))
            ->take(self::MAX_FAILURES)
            ->map(fn (string $error): string => mb_strcut($error, 0, 2000))
            ->values()
            ->all();

        $report = $lastSuccess?->result_summary ? mb_strcut(trim($lastSuccess->result_summary), 0, self::REPORT_LIMIT_BYTES) : null;

        $steps = $lastSuccess === null ? [] : TaskLog::query()
            ->where('yak_task_id', $lastSuccess->id)
            ->where('message', 'like', '⚡%')
            ->orderBy('id')
            ->get()
            ->filter(fn (TaskLog $log): bool => data_get($log->metadata, 'exit_code') === 0)
            ->map(fn (TaskLog $log): string => mb_strcut(trim((string) data_get($log->metadata, 'input.command')), 0, self::COMMAND_LIMIT_BYTES))
            ->filter(fn (string $command): bool => $command !== '')
            ->take(self::MAX_COMMANDS)
            ->values()
            ->all();

        /** @var list<string> $steps */
        /** @var list<string> $failures */
        if ($report === null && $steps === [] && $failures === []) {
            return null;
        }

        return ['report' => $report, 'steps' => $steps, 'failures' => $failures];
    }
}
