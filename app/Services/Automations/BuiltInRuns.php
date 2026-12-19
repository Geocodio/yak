<?php

namespace App\Services\Automations;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\YakTask;
use App\Services\Automations\Steps\StepPayload;
use App\Services\Automations\Steps\WorkItem;
use Illuminate\Support\Str;
use Throwable;

/**
 * What a built-in job leaves on the board of its automation: a run for each task the engine starts, with the version
 * it ran on, the item it worked on and, when the task ends, what it came to. The engines keep their own locks, claims
 * and caps; a failure here never stops one of them.
 *
 * A run is not a turn of an automation thread: the task is an ordinary Yak task with the source of the job, so no
 * automation rule (a pause after two failures, the run limit) applies to it.
 */
class BuiltInRuns
{
    public function __construct(private readonly BuiltInAutomations $builtIns) {}

    /**
     * Records that the engine started the task. The payload is the item of the task, fenced as data like a step's.
     */
    public function started(BuiltInAutomation $builtIn, YakTask $task): ?AutomationRun
    {
        try {
            $automation = $this->builtIns->row($builtIn);
            $item = new WorkItem((string) $task->external_id, (string) $task->description, $task->external_url, (array) json_decode((string) $task->context, true));

            return $automation->runs()->create([
                'reason' => $builtIn->trigger() === AutomationTrigger::Time ? AutomationRunReason::Time : AutomationRunReason::Call,
                'state' => AutomationRunState::Running,
                'headline' => Str::limit((string) $task->description, 200),
                'payload' => mb_substr(StepPayload::text([$item]), 0, 16384),
                'repository' => $task->repo,
                'automation_version_id' => $automation->current_version_id,
                'acts_for_user_id' => $task->responsible_user_id,
                'allowed_writes' => [],
                'thread_id' => $task->thread_id,
                'started_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * The task ended: its run comes to a result when it opened a PR or has suggestions, to a quiet end when it found
     * nothing to change, and to a failure when it did not finish.
     */
    public function finished(YakTask $task): void
    {
        if (BuiltInAutomation::tryFrom((string) $task->source) === null || $task->thread_id === null || $task->parent_task_id !== null || ! in_array($task->status, [TaskStatus::Success, TaskStatus::Failed, TaskStatus::Expired, TaskStatus::Cancelled], true)) {
            return;
        }

        $run = AutomationRun::query()->where('thread_id', $task->thread_id)->where('state', AutomationRunState::Running)
            ->whereHas('automation', fn ($automation) => $automation->whereNotNull('built_in'))->latest('id')->first();

        if ($run === null) {
            return;
        }

        [$state, $headline] = match (true) {
            $task->status !== TaskStatus::Success => [AutomationRunState::Failed, $task->status === TaskStatus::Cancelled ? 'The run was cancelled.' : 'The run did not finish.'],
            $task->pr_url !== null => [AutomationRunState::Result, "Opened {$task->pr_url}"],
            $task->source === BuiltInAutomation::TunePrReviews->value => [AutomationRunState::Result, 'Suggestions are ready for an admin.'],
            default => [AutomationRunState::Quiet, null],
        };

        $run->forceFill(['state' => $state, 'headline' => $headline ?? $run->headline, 'finished_at' => now()])->save();
    }

    /**
     * The words of the team for the job, which go after the prompt of the engine: what the automation says when it is
     * not Yak's own version, and the note of the repository. Empty when the team added nothing.
     */
    public function extraInstructions(string $source, string $repository): string
    {
        $builtIn = BuiltInAutomation::tryFrom($source);
        $automation = $builtIn === null ? null : Automation::query()->where('built_in', $builtIn->value)->first();

        if ($builtIn === null || $automation === null) {
            return '';
        }

        $parts = array_filter([
            trim($automation->prompt) !== trim($builtIn->defaultPrompt()) ? trim($automation->prompt) : '',
            trim((string) ($automation->repository_notes[$repository] ?? '')),
        ]);

        return $parts === [] ? '' : "\n\n---\n\n**Instructions from the team for this job:**\n\n" . implode("\n\n", $parts);
    }
}
