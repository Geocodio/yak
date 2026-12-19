<?php

namespace App\Channels\Sentry;

use App\DataTransferObjects\TaskDescription;
use App\Enums\BuiltInAutomation;
use App\Jobs\RunYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\BuiltInRuns;
use App\Services\ObservationRecorder;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskLogger;
use Illuminate\Support\Facades\Cache;

/**
 * Turns one Sentry issue into a task. The alert webhook and the daily backlog sweep both come through here, so
 * both apply the same checks in the same order: the filters, an earlier task for the issue, the switch, and the
 * daily limit of the repository.
 */
class SentryIssueIntake
{
    public function __construct(private readonly BuiltInAutomations $builtIns) {}

    public function handle(TaskDescription $description, ?Repository $repository): IntakeResult
    {
        $rejection = Filter::rejectionReason(
            culprit: (string) ($description->metadata['culprit'] ?? ''),
            title: (string) ($description->metadata['error'] ?? ''),
        );

        if ($rejection !== null) {
            return new IntakeResult('rejected', reason: $rejection);
        }

        if ($repository === null) {
            return new IntakeResult('rejected', reason: 'unknown_project');
        }

        // The count and the insert sit under one lock, so two alerts at the limit cannot both get through.
        return Cache::lock("sentry-intake:{$repository->id}", 15)->block(10, fn (): IntakeResult => $this->admit($description, $repository));
    }

    public function startedToday(Repository $repository): int
    {
        return YakTask::query()->where('source', 'sentry')->where('repo', $repository->slug)->where('created_at', '>=', now()->startOfDay())->count();
    }

    private function admit(TaskDescription $description, Repository $repository): IntakeResult
    {
        $slug = $repository->slug;
        $issueUrl = $description->metadata['sentry_issue_url'] ?: null;

        $existingTask = YakTask::where('external_id', $description->externalId)->where('repo', $slug)->first();

        if ($existingTask !== null) {
            ObservationRecorder::declined(
                source: 'sentry',
                kind: 'sentry.duplicate',
                summary: "Sentry issue \"{$description->title}\" fired again, but task #{$existingTask->id} already covers it.",
                repo: $slug,
                subject: $description->externalId,
                referenceUrl: $issueUrl,
                task: $existingTask,
                metadata: ['title' => $description->title],
            );

            return new IntakeResult('duplicate', $existingTask);
        }

        if (! $this->builtIns->allows(BuiltInAutomation::SentryIssues, $repository)) {
            $this->builtIns->recordStopped(BuiltInAutomation::SentryIssues, $repository, "Sentry issue \"{$description->title}\" fired", $description->externalId, $issueUrl, ['title' => $description->title]);

            return new IntakeResult('turned_off');
        }

        $limit = SentryPolicy::for($repository)->values['dailyLimit'];

        if ($this->startedToday($repository) >= $limit) {
            ObservationRecorder::declined(
                source: 'sentry',
                kind: 'sentry.over_daily_limit',
                summary: "Sentry issue \"{$description->title}\" fired, but Yak already started {$limit} Sentry threads in {$slug} today, so it waits for the next day.",
                repo: $slug,
                subject: $description->externalId,
                referenceUrl: $issueUrl,
                metadata: ['title' => $description->title, 'dailyLimit' => $limit],
            );

            return new IntakeResult('over_daily_limit');
        }

        $task = YakTask::create([
            'source' => 'sentry',
            'repo' => $slug,
            'external_id' => $description->externalId,
            'external_url' => $issueUrl,
            'description' => $description->body,
            'context' => json_encode($description->metadata),
            'mode' => 'fix',
            'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, null, $slug),
            'responsible_user_id' => app(ResponsiblePersonResolver::class)->resolveUser(null, null, $slug)?->id,
        ]);

        TaskLogger::info($task, 'Task created', ['source' => 'sentry', 'repo' => $slug]);
        app(BuiltInRuns::class)->started(BuiltInAutomation::SentryIssues, $task);
        app(AgentJobDispatcher::class)->dispatch($task, RunYakJob::class);

        ObservationRecorder::acted(
            source: 'sentry',
            kind: 'sentry.task_created',
            summary: "Sentry issue \"{$description->title}\" fired; opened task #{$task->id}.",
            repo: $slug,
            subject: $description->externalId,
            referenceUrl: $task->external_url,
            task: $task,
            metadata: ['title' => $description->title],
        );

        return new IntakeResult('created', $task);
    }
}
