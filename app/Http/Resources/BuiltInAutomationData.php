<?php

namespace App\Http\Resources;

use App\Channels\Sentry\SentryPolicy;
use App\Channels\Sentry\Service as SentryService;
use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * One job that Yak starts by itself, as the Automations page shows it. Its runs are the tasks it created.
 * The array shape is the source of truth for `BuiltInAutomationRow` in `resources/js/types/automations.ts`.
 * `sentryPolicy` and `sentryAlertSummary` are only set on the Sentry row. Admins save the policy with the
 * `automations.built-in.sentry-policy.update` route (PUT of all five fields).
 *
 * @phpstan-import-type RunMark from AutomationRowData
 *
 * @phpstan-type BuiltInAutomationShape array{id: string, name: string, description: string, trigger: string, triggerText: string, may: list<string>, isActive: bool, setUpUrl: string|null, repositories: list<array{slug: string, isExcluded: bool}>, runs: list<RunMark>, lastResult: RunMark|null, canEdit: bool, sentryPolicy: PolicyValues|null, sentryAlertSummary: array{activeCount: int, failedCount: int, repositoryCount: int, isConfigured: bool}|null}
 *
 * @phpstan-import-type PolicyValues from SentryPolicy
 */
final class BuiltInAutomationData
{
    /**
     * @return list<BuiltInAutomationShape>
     */
    public static function all(User $viewer): array
    {
        return array_map(fn (BuiltInAutomation $automation): array => self::for($automation, $viewer), BuiltInAutomation::cases());
    }

    /**
     * @return BuiltInAutomationShape
     */
    public static function for(BuiltInAutomation $automation, User $viewer): array
    {
        $builtIns = app(BuiltInAutomations::class);
        $lastResult = self::tasks($automation)->whereNotNull('pr_url')->first();

        return [
            'id' => $automation->value,
            'name' => $automation->label(),
            'description' => $automation->description(),
            'trigger' => $automation->trigger()->value,
            'triggerText' => $automation->triggerText(),
            'may' => $automation->may(),
            'isActive' => $builtIns->isOn($automation),
            'setUpUrl' => $builtIns->isConnected($automation) ? null : route('channels'),
            'repositories' => array_values($builtIns->repositories($automation)->map(fn (Repository $repository): array => ['slug' => $repository->slug, 'isExcluded' => $builtIns->isExcluded($automation, $repository)])->all()),
            'runs' => self::runs($automation, $viewer, AutomationRowData::RUNS_SHOWN),
            'lastResult' => $lastResult === null ? null : self::mark($lastResult, $viewer),
            'canEdit' => $viewer->isAdmin(),
            'sentryPolicy' => $automation === BuiltInAutomation::SentryIssues ? SentryPolicy::global()->values : null,
            'sentryAlertSummary' => $automation === BuiltInAutomation::SentryIssues ? [
                'activeCount' => SentryAlert::query()->where('status', 'active')->count(),
                'failedCount' => SentryAlert::query()->where('status', 'failed')->count(),
                'repositoryCount' => $builtIns->repositories($automation)->count(),
                'isConfigured' => app(SentryService::class)->canSyncAlerts(),
            ] : null,
        ];
    }

    /**
     * @return list<RunMark>
     */
    public static function runs(BuiltInAutomation $automation, User $viewer, int $limit): array
    {
        $tasks = self::tasks($automation)->limit($limit)->get();
        app(RepositoryPeople::class)->readFamilies($tasks->pluck('thread'));

        return array_values($tasks->map(fn (YakTask $task): array => self::mark($task, $viewer))->all());
    }

    /**
     * The tasks the job started, newest first. A follow-up continues a task and is not a run of its own.
     *
     * @return Builder<YakTask>
     */
    private static function tasks(BuiltInAutomation $automation): Builder
    {
        return YakTask::query()->where('source', $automation->value)->whereNull('parent_task_id')->with('thread')->latest('id');
    }

    /**
     * @return RunMark
     */
    private static function mark(YakTask $task, User $viewer): array
    {
        $mayOpen = $task->thread !== null && app(ThreadAccess::class)->canSee($viewer, $task->thread);
        $state = self::state($task);

        return [
            'id' => $task->id,
            'state' => $state->value,
            'headline' => match (true) {
                ! $mayOpen => null,
                $state === AutomationRunState::Result => "PR #{$task->pullRequestNumber()}: {$task->headline()}",
                $state === AutomationRunState::Quiet => "No PR: {$task->headline()}",
                default => $task->headline(),
            },
            'at' => ($task->completed_at ?? $task->created_at)?->toIso8601String() ?? '',
            'threadId' => $mayOpen ? $task->thread->public_id : null,
        ];
    }

    private static function state(YakTask $task): AutomationRunState
    {
        return match (true) {
            $task->pr_url !== null => AutomationRunState::Result,
            $task->status === TaskStatus::Success => AutomationRunState::Quiet,
            $task->status === TaskStatus::Failed, $task->status === TaskStatus::Expired => AutomationRunState::Failed,
            $task->status === TaskStatus::Cancelled => AutomationRunState::Skipped,
            $task->status === TaskStatus::Pending => AutomationRunState::Waiting,
            default => AutomationRunState::Running,
        };
    }
}
