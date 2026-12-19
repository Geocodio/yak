<?php

namespace App\Services\PreviewRepair;

use App\Channels\Slack\PreviewRepairMessenger;
use App\Enums\BuiltInAutomation;
use App\Enums\PreviewRepairVerdict;
use App\Jobs\RunYakJob;
use App\Models\BranchDeployment;
use App\Models\PreviewRepair;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\BuiltInRuns;
use App\Services\ObservationRecorder;
use App\Services\PreviewManifestResolver;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskLogger;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides what happens when a preview fails: attach it to the live repair
 * of the same cause, or start a new investigation task.
 *
 * One cause gets one task, however many previews it breaks. A repair
 * task's own preview never starts another task, a preview already
 * investigated at the same commit is not investigated again, and a
 * repository gets at most DAILY_CAP_PER_REPOSITORY new tasks a day.
 */
class PreviewFailureReporter
{
    public const SOURCE = 'preview-repair';

    public const DAILY_CAP_PER_REPOSITORY = BuiltInAutomation::PREVIEW_INVESTIGATIONS_PER_DAY;

    public function __construct(
        private readonly PreviewRepairMessenger $messenger,
        private readonly AgentJobDispatcher $dispatcher,
        private readonly PreviewManifestResolver $manifests,
        private readonly ResponsiblePersonResolver $responsiblePeople,
        private readonly BuiltInAutomations $builtIns,
    ) {}

    /**
     * @param  string|null  $commitSha  the commit that failed; a failed refresh passes the commit it was moving to
     */
    public function report(BranchDeployment $deployment, ?string $exceptionMessage = null, ?string $commitSha = null): ?PreviewRepair
    {
        $headSha = $commitSha ?? $deployment->current_commit_sha;

        $repository = $deployment->repository;

        if (! $repository->deployments_enabled) {
            return null;
        }

        if (! $this->builtIns->allows(BuiltInAutomation::PreviewRepairs, $repository)) {
            $this->builtIns->recordStopped(BuiltInAutomation::PreviewRepairs, $repository, "The preview for {$deployment->branch_name} failed", "deployment:{$deployment->id}", route('deployments.show', $deployment), self::details($deployment, $headSha));

            return null;
        }

        if ($this->isRepairTaskBranch($repository, $deployment)) {
            $this->decline($repository, $deployment, 'preview_repair.loop_guard', "The preview of repair branch {$deployment->branch_name} failed; no new investigation.", self::details($deployment, $headSha));
            $this->messenger->repairPreviewFailed($deployment);

            return null;
        }

        $fingerprint = PreviewFailureFingerprint::for($deployment, $exceptionMessage);
        $details = self::details($deployment, $headSha, $fingerprint);
        $capReached = false;

        // Resolving the recipe can call GitHub, so it happens before the
        // repository row is locked.
        $manifest = $this->manifests->manifestFor($deployment, $headSha);

        /** @var array{0: PreviewRepair|null, 1: YakTask|null} $outcome */
        $outcome = DB::transaction(function () use ($repository, $deployment, $fingerprint, $exceptionMessage, $headSha, $manifest, $details, &$capReached): array {
            Repository::query()->whereKey($repository->id)->lockForUpdate()->first();

            $live = PreviewRepair::liveFor($repository, $fingerprint->hash);

            if ($live !== null) {
                $this->attach($live, $deployment, $headSha);
                $live->update(['last_failed_at' => now()]);
                $this->decline($repository, $deployment, 'preview_repair.duplicate', "The preview for {$deployment->branch_name} failed for the same reason as repair #{$live->id}.", $details, $live->task);

                return [$live, null];
            }

            if ($this->wasInvestigated($deployment, $headSha)) {
                $this->decline($repository, $deployment, 'preview_repair.already_investigated', "The preview for {$deployment->branch_name} was already investigated at this commit.", $details);

                return [null, null];
            }

            if ($this->tasksStartedToday($repository) >= $this->builtIns->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', self::DAILY_CAP_PER_REPOSITORY)) {
                $this->decline($repository, $deployment, 'preview_repair.capped', "Preview investigations for {$repository->slug} reached the daily limit.", $details);
                $capReached = true;

                return [null, null];
            }

            $previewRepair = PreviewRepair::create([
                'repository_id' => $repository->id,
                'fingerprint' => $fingerprint->hash,
                'phase' => $fingerprint->phase,
                'error_excerpt' => $fingerprint->excerpt,
                'verdict' => PreviewRepairVerdict::Pending,
                'first_failed_at' => now(),
                'last_failed_at' => now(),
            ]);

            $task = $this->createTask($previewRepair, $deployment, $fingerprint, $exceptionMessage, $headSha, $manifest);
            $previewRepair->update(['yak_task_id' => $task->id]);
            $this->attach($previewRepair, $deployment, $headSha);

            return [$previewRepair, $task];
        });

        [$previewRepair, $task] = $outcome;

        if ($capReached && Cache::add("preview-repair-cap:{$repository->id}:" . today()->toDateString(), true, now()->endOfDay())) {
            $this->messenger->capReached($repository);
        }

        if ($task !== null && $previewRepair !== null) {
            TaskLogger::info($task, 'Task created', ['source' => self::SOURCE, 'repo' => $repository->slug]);
            app(BuiltInRuns::class)->started(BuiltInAutomation::PreviewRepairs, $task);
            $this->dispatcher->dispatch($task, RunYakJob::class);

            ObservationRecorder::acted(
                source: self::SOURCE,
                kind: 'preview_repair.task_created',
                summary: "The preview for {$deployment->branch_name} failed in {$previewRepair->phase}; opened task #{$task->id}.",
                repo: $repository->slug,
                subject: "deployment:{$deployment->id}",
                referenceUrl: $task->external_url,
                task: $task,
                metadata: $details,
            );
        }

        return $previewRepair;
    }

    private function isRepairTaskBranch(Repository $repository, BranchDeployment $deployment): bool
    {
        return YakTask::query()
            ->where('source', self::SOURCE)
            ->where('repo', $repository->slug)
            ->where('branch_name', $deployment->branch_name)
            ->exists();
    }

    private function wasInvestigated(BranchDeployment $deployment, ?string $headSha): bool
    {
        return $headSha !== null && DB::table('preview_repair_deployments')
            ->where('branch_deployment_id', $deployment->id)
            ->where('head_sha', $headSha)
            ->exists();
    }

    private function tasksStartedToday(Repository $repository): int
    {
        return YakTask::query()
            ->where('source', self::SOURCE)
            ->where('repo', $repository->slug)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
    }

    private function attach(PreviewRepair $previewRepair, BranchDeployment $deployment, ?string $headSha): void
    {
        $previewRepair->deployments()->syncWithoutDetaching([
            $deployment->id => ['head_sha' => $headSha, 'failed_at' => now()],
        ]);
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function createTask(PreviewRepair $previewRepair, BranchDeployment $deployment, PreviewFailureFingerprint $fingerprint, ?string $exceptionMessage, ?string $headSha, array $manifest): YakTask
    {
        $slug = $deployment->repository->slug;
        $failingCommand = $deployment->logs()->where('level', 'error')->where('phase', $fingerprint->phase)->latest('id')->value('message');

        return YakTask::create([
            'source' => self::SOURCE,
            'repo' => $slug,
            'external_id' => "preview-repair-{$previewRepair->id}",
            'external_url' => route('deployments.show', $deployment),
            'description' => "Preview for {$deployment->branch_name} failed in {$fingerprint->phase}",
            'context' => json_encode([
                'preview_repair_id' => $previewRepair->id,
                'deployment_id' => $deployment->id,
                'branch_name' => $deployment->branch_name,
                'pr_number' => $deployment->pr_number,
                'head_sha' => $headSha,
                'phase' => $fingerprint->phase,
                'failure_reason' => $exceptionMessage ?? $deployment->failure_reason,
                'error_excerpt' => $fingerprint->excerpt,
                'failing_command' => $failingCommand,
                'manifest' => $manifest,
                'template_version' => $deployment->template_version,
            ]),
            'mode' => 'fix',
            'responsible_name' => $this->responsiblePeople->resolve(null, null, $slug),
            'responsible_user_id' => $this->responsiblePeople->resolveUser(null, null, $slug)?->id,
        ]);
    }

    /**
     * What the Observations page shows about the failed preview.
     *
     * @return array<string, string|int>
     */
    private static function details(BranchDeployment $deployment, ?string $headSha, ?PreviewFailureFingerprint $fingerprint = null): array
    {
        $lines = explode("\n", (string) preg_replace('/\e\[[0-9;]*m/', '', $fingerprint->excerpt ?? ''));
        $lastLine = (string) array_last(array_filter(array_map(trim(...), $lines)));

        return array_filter([
            'branch' => $deployment->branch_name,
            'pr_number' => $deployment->pr_number,
            'commit_sha' => $headSha,
            'phase' => $fingerprint?->phase,
            'error' => Str::limit(SecretRedactor::redact($lastLine), 300),
        ]);
    }

    /**
     * @param  array<string, string|int>  $metadata
     */
    private function decline(Repository $repository, BranchDeployment $deployment, string $kind, string $summary, array $metadata, ?YakTask $task = null): void
    {
        ObservationRecorder::declined(
            source: self::SOURCE,
            kind: $kind,
            summary: $summary,
            repo: $repository->slug,
            subject: "deployment:{$deployment->id}",
            referenceUrl: route('deployments.show', $deployment),
            task: $task,
            metadata: $metadata,
        );
    }
}
