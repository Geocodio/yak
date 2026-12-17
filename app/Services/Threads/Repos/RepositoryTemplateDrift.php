<?php

namespace App\Services\Threads\Repos;

use App\Enums\TaskMode;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\IncusSandboxManager;
use App\Services\ResponsiblePersonResolver;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Str;

/**
 * Keeps sandboxes from being cloned off a repository template that was built from an
 * outdated yak-base image. A stale template is destroyed and a Setup task rebuilds it; the
 * callers wait for that setup instead of cloning.
 */
class RepositoryTemplateDrift
{
    public function __construct(
        private readonly IncusSandboxManager $sandbox,
        private readonly AgentJobDispatcher $dispatcher,
    ) {}

    /**
     * True when the repository has no template a sandbox may be cloned from right now: the
     * template is stale (it is invalidated and one Setup task is dispatched), or there is no
     * template. A repository that was never set up gets one Setup task unless one is pending or
     * running; after a failed setup the caller only waits, because a wake can come every minute.
     * A person re-running setup, a new thread ({@see ThreadStarter}) or the usage limit's reset
     * ({@see ThreadsAwaitingRepository::rerunAfterUsageLimit()}) starts the next one. A thread
     * sandbox never starts from the bare base image, whose workspace is empty; a template set up
     * before versioned snapshots still counts.
     */
    public function mustWait(Repository $repository): bool
    {
        if ($repository->is_workspace) {
            return false;
        }

        if (! $this->sandbox->isTemplateUpToDate($repository)) {
            $this->invalidateAndSetUp($repository, $this->reasonFor($repository));

            return true;
        }

        if (! empty($repository->sandbox_snapshot) || $this->sandbox->hasSnapshot($repository)) {
            return false;
        }

        // An inactive repository is never set up by itself.
        if ($repository->is_active && ! in_array($repository->setup_status, ['pending', 'running', 'failed'], true)) {
            $this->dispatchSetupTask($repository, 'no sandbox template');
        }

        return true;
    }

    /**
     * Why the template is not current: the base image changed, or it was built for the other kind of repo.
     */
    public function reasonFor(Repository $repository): string
    {
        if ((int) $repository->sandbox_base_version !== (int) config('yak.sandbox.base_version', 1)
            || (string) $repository->sandbox_base_extras_hash !== (string) config('yak.sandbox.base_extras_hash', '')) {
            return 'yak-base updated';
        }

        return $repository->isPublicOnGitHub() ? 'sandbox is rebuilt for a public repo' : 'sandbox is rebuilt with build credentials';
    }

    public function invalidateAndSetUp(Repository $repository, string $reason = 'yak-base updated'): YakTask
    {
        if (($inFlight = $repository->inFlightSetupTask()) !== null) {
            return $inFlight;
        }

        $this->sandbox->invalidateTemplate($repository);

        return $this->dispatchSetupTask($repository, $reason);
    }

    public function dispatchSetupTask(Repository $repository, string $reason = 'yak-base updated'): YakTask
    {
        if (($inFlight = $repository->inFlightSetupTask()) !== null) {
            return $inFlight;
        }

        $setupTask = YakTask::create([
            'repo' => $repository->slug,
            'external_id' => 'setup-' . Str::random(8),
            'mode' => TaskMode::Setup,
            'description' => "Re-provision sandbox for {$repository->name} ({$reason})",
            'source' => 'system',
            'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, null, $repository->slug),
        ]);

        $repository->update([
            'setup_task_id' => $setupTask->id,
            'setup_status' => 'pending',
        ]);

        $this->dispatcher->dispatch($setupTask, SetupYakJob::class);

        return $setupTask;
    }
}
