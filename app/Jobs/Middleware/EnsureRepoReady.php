<?php

namespace App\Jobs\Middleware;

use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Tasks\StopNotifier;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\Repos\RepositorySetupProgress;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\Repos\ThreadsAwaitingRepository;
use App\Services\Threads\SetupScriptHash;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Refuses to run a task against a repository that hasn't been set up yet,
 * or whose sandbox template was built from an outdated yak-base image.
 *
 * A repo is "set up" when `SetupYakJob` has built its sandbox template
 * and stored the snapshot reference on the row. Without that, the agent
 * would fall back to the empty `yak-base` template and the task would
 * have no repository contents to work with.
 *
 * A repo is "current" when its stored `sandbox_base_version` matches
 * `config('yak.sandbox.base_version')`. On drift, the stale template is
 * destroyed and a fresh `SetupYakJob` is dispatched automatically; the
 * current task is failed with a clear message so the user can retry once
 * setup completes.
 */
class EnsureRepoReady
{
    /**
     * @param  Closure(object): void  $next
     */
    public function handle(object $job, Closure $next): void
    {
        $task = $job->task ?? null;

        if (! $task instanceof YakTask) {
            $next($job);

            return;
        }

        $repository = Repository::where('slug', $task->repo)->first();

        if ($repository === null) {
            $this->refuse(
                $job,
                $task,
                "Repository '{$task->repo}' not found",
                TaskStop::repositoryUnknown(array_values(Repository::selectable()->where('is_active', true)->get()->map(fn (Repository $active): string => $active->slug)->all()), "Repository '{$task->repo}' not found"),
            );

            return;
        }

        // The workspace has no template to build: its sandbox starts from the base image.
        if ($repository->is_workspace) {
            $next($job);

            return;
        }

        if ($task->thread_id !== null && $this->waitForTemplate($task, $repository)) {
            return;
        }

        if (empty($repository->sandbox_snapshot)) {
            $this->parkForSetup(
                $job,
                $task,
                $repository,
                'Repository has no workspace yet; setup started.',
            );

            return;
        }

        $sandbox = app(IncusSandboxManager::class);

        if (! $sandbox->isTemplateUpToDate($repository)) {
            $currentVersion = (int) config('yak.sandbox.base_version', 1);
            $storedLabel = $repository->sandbox_base_version === null
                ? 'legacy (unversioned)'
                : 'v' . (int) $repository->sandbox_base_version;

            $cause = app(RepositoryTemplateDrift::class)->reasonFor($repository);
            $sandbox->invalidateTemplate($repository);
            $setupTask = app(RepositoryTemplateDrift::class)->dispatchSetupTask($repository, $cause);

            $reason = sprintf(
                '%s. A fresh Setup task (#%d) has been dispatched — retry this task once setup completes.',
                $cause === 'yak-base updated' ? sprintf('Sandbox base image updated (%s → v%d)', $storedLabel, $currentVersion) : ucfirst($cause),
                $setupTask->id,
            );

            $this->parkForSetup($job, $task, $repository, $reason);

            return;
        }

        $templateInputChange = $this->templateInputChange($repository);

        if ($templateInputChange !== null) {
            $sandbox->invalidateTemplate($repository);
            $setupTask = app(RepositoryTemplateDrift::class)->dispatchSetupTask($repository, $templateInputChange);

            $this->parkForSetup(
                $job,
                $task,
                $repository,
                sprintf('%s. A fresh Setup task (#%d) has been dispatched. Retry this task once setup completes.', $templateInputChange, $setupTask->id),
            );

            return;
        }

        $next($job);
    }

    /**
     * A thread task whose repository has no usable template does not fail: the thread waits
     * for the repository and ThreadsAwaitingRepository starts the task once setup succeeds.
     * A stale or changed template is invalidated and rebuilt here, a never-built one is set up,
     * each with one Setup task unless a setup is already pending or running.
     */
    private function waitForTemplate(YakTask $task, Repository $repository): bool
    {
        if ($task->status !== TaskStatus::Pending && ! $task->status->canTransitionTo(TaskStatus::Pending)) {
            return false;
        }

        $drift = app(RepositoryTemplateDrift::class);
        $detail = empty($repository->sandbox_snapshot) && ! in_array($repository->setup_status, ['pending', 'running'], true)
            ? 'Repository has no workspace yet; setup started.'
            : 'The repository workspace is being rebuilt.';

        // A task starts once, so it may start the setup again after a failure; a sandbox wake only waits.
        if ($repository->setup_status === 'failed' && empty($repository->sandbox_snapshot)) {
            $drift->dispatchSetupTask($repository, 'first task for this repository');
        }

        $mustWait = $drift->mustWait($repository);

        $templateInputChange = $mustWait ? null : $this->templateInputChange($repository);

        if ($templateInputChange !== null) {
            $drift->invalidateAndSetUp($repository, $templateInputChange);
            $mustWait = true;
            $detail = "{$templateInputChange}; a fresh setup started.";
        }

        if (! $mustWait) {
            return false;
        }

        $task->update(['status' => TaskStatus::Pending]);

        $wasWaiting = in_array(Thread::query()->withoutGlobalScopes()->whereKey($task->thread_id)->value('blocked_reason'), [ThreadBlockReason::WaitingForRepository, ThreadBlockReason::RepositorySetupFailed], true);
        $block = RepositorySetupProgress::blockReason($repository);

        Thread::query()->withoutGlobalScopes()->whereKey($task->thread_id)->update([
            'blocked_reason' => $block,
            'blocked_at' => now(),
        ]);

        if ($this->hasFinishedSetupMeanwhile($repository)) {
            app(ThreadsAwaitingRepository::class)->release($repository);
        } elseif (! $wasWaiting) {
            StopNotifier::notify($task, $block === ThreadBlockReason::RepositorySetupFailed
                ? TaskStop::setupFailed($repository->slug, RepositorySetupProgress::failureReason($repository) ?? 'Setup failed')
                : TaskStop::refreshingWorkspace($repository->slug, $detail), NotificationType::Retry);
        }

        return true;
    }

    /**
     * Names the template input that changed on the default branch: `.yak/setup.sh`, or
     * `.yak/preview.yml`, whose dev server runs on the image the template stored. A file missing
     * on the default branch, a failed read, or a template built before its fingerprint was
     * stored never triggers a rebuild.
     */
    private function templateInputChange(Repository $repository): ?string
    {
        $hashes = app(SetupScriptHash::class);
        $inputs = [
            SetupScriptHash::SCRIPT_PATH => $repository->setup_script_hash,
            SetupScriptHash::PREVIEW_MANIFEST_PATH => $repository->preview_manifest_hash,
        ];

        foreach ($inputs as $path => $stored) {
            if ($path === SetupScriptHash::PREVIEW_MANIFEST_PATH && $stored === null) {
                continue;
            }

            try {
                $current = $hashes->forDefaultBranch($repository, $path);
            } catch (\Throwable $exception) {
                report($exception);

                continue;
            }

            if ($current !== null && $current !== $stored) {
                return "{$path} changed";
            }
        }

        return null;
    }

    /**
     * Fails the task but marks it to continue once the repository's setup finishes, starting
     * that setup unless one is already pending or running. Tasks the state machine will not
     * move to Failed are refused instead because nothing could resume them. Thread tasks wait
     * on their thread instead and never reach this method.
     */
    private function parkForSetup(object $job, YakTask $task, Repository $repository, string $detail): void
    {
        if (! $this->markFailed($task, $detail)) {
            StopNotifier::notify($task, TaskStop::yakSideProblem($detail));
            $this->failJob($job, $detail);

            return;
        }

        $task->update(['resume_after_setup_at' => now()]);

        if ($this->hasFinishedSetupMeanwhile($repository)) {
            $task->update(['resume_after_setup_at' => null]);

            try {
                app(TaskActions::class)->retry($task);
            } catch (\Throwable $exception) {
                report($exception);
            }

            $this->failJob($job, $detail);

            return;
        }

        if (! in_array($repository->setup_status, ['pending', 'running'], true)) {
            app(RepositoryTemplateDrift::class)->dispatchSetupTask($repository, 'first task for this repository');
        }

        StopNotifier::notify($task, TaskStop::refreshingWorkspace($repository->slug, $detail), NotificationType::Retry);

        $this->failJob($job, $detail);
    }

    /** Setup can finish between reading the repository and marking the task, and nothing would continue the task then. */
    private function hasFinishedSetupMeanwhile(Repository $repository): bool
    {
        $current = Repository::find($repository->id);

        return $current?->setup_status === 'ready' && ! empty($current->sandbox_snapshot);
    }

    private function refuse(object $job, YakTask $task, string $reason, ?TaskStop $stop = null): void
    {
        Log::channel('yak')->warning('Refusing task on un-ready repository', [
            'job' => $job::class,
            'task_id' => $task->id,
            'repo' => $task->repo,
            'reason' => $reason,
        ]);

        $this->markFailed($task, $reason);

        StopNotifier::notify($task, $stop ?? TaskStop::yakSideProblem($reason));

        $this->failJob($job, $reason);
    }

    /** Returns whether the task actually reached Failed. */
    private function markFailed(YakTask $task, string $reason): bool
    {
        // Guard against invalid state transitions (e.g. from
        // AwaitingClarification). We still want the task marked done even
        // if the state machine refuses, so fall back to a direct set.
        try {
            $task->update([
                'status' => TaskStatus::Failed,
                'error_log' => $reason,
                'completed_at' => now(),
            ]);

            return true;
        } catch (\Throwable $e) {
            $task->refresh()->forceFill([
                'error_log' => $reason,
                'completed_at' => now(),
            ])->save();

            return false;
        }
    }

    private function failJob(object $job, string $reason): void
    {
        if (method_exists($job, 'fail')) {
            $job->fail(new \RuntimeException($reason));
        }
    }
}
