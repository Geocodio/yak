<?php

namespace App\Channels\Drone;

use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\TaskLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('yak:poll-drone-ci')]
#[Description('Poll Drone CI for awaiting_ci tasks (Drone has no outbound webhooks)')]
class PollCommand extends Command
{
    /** Written when a Drone poll turns up a finished build for a task. */
    public const RESULT_LOG_MESSAGE = 'CI result polled from Drone';

    public function handle(BuildScanner $scanner): int
    {
        $droneRepoSlugs = Repository::selectable()->where('is_active', true)->get()
            ->filter(fn (Repository $repository): bool => $repository->settings()->ciSystem() === 'drone')
            ->pluck('slug')
            ->all();

        if ($droneRepoSlugs === []) {
            return self::SUCCESS;
        }

        $tasks = YakTask::where('status', TaskStatus::AwaitingCi)
            ->whereNotNull('branch_name')
            ->whereIn('repo', $droneRepoSlugs)
            ->get();

        foreach ($tasks as $task) {
            $repository = Repository::firstWhere('slug', $task->repo);

            if ($repository === null) {
                continue;
            }

            $notBefore = $task->updated_at ?? $task->created_at;

            if ($notBefore === null) {
                continue;
            }

            try {
                $result = $scanner->pollBranchStatus(
                    $repository,
                    (string) $task->branch_name,
                    $notBefore,
                );
            } catch (\Throwable $e) {
                Log::warning('Drone poll failed', [
                    'task_id' => $task->id,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if ($result === null) {
                continue;
            }

            TaskLogger::info($task, self::RESULT_LOG_MESSAGE, [
                'passed' => $result->passed,
                'build_id' => $result->externalId,
            ]);

            ProcessCIResultJob::dispatch($task, $result->passed, $result->output);
        }

        return self::SUCCESS;
    }
}
