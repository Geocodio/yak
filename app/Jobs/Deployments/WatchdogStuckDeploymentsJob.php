<?php

namespace App\Jobs\Deployments;

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Observers\BranchDeploymentObserver;
use App\Services\Datasets\DatasetVolumes;
use App\Services\DeploymentContainerManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class WatchdogStuckDeploymentsJob implements ShouldQueue
{
    use Queueable;

    /** Each check can take a 30 s `incus info`, so one run stays far inside the worker's 900 s; the rest wait for the next run. */
    private const MAX_PER_RUN = 10;

    public function __construct()
    {
        $this->onQueue('yak-deployments');
    }

    public function handle(): void
    {
        $startingCutoff = now()->subMinutes($this->startingMinutes());
        $destroyingCutoff = now()->subMinutes((int) config('yak.deployments.stuck_destroying_minutes'));

        // updated_at is the freshest signal that something happened to the
        // row — covers both "DeployBranchJob died after flipping to Starting"
        // and "DestroyDeploymentJob exhausted its 3 tries". Without this
        // watchdog these rows wedge forever and pin their ZFS datasets.
        $stuck = BranchDeployment::query()
            ->where(function ($q) use ($startingCutoff, $destroyingCutoff) {
                $q->where(function ($q) use ($startingCutoff) {
                    $q->where('status', DeploymentStatus::Starting->value)
                        ->where('updated_at', '<', $startingCutoff);
                })->orWhere(function ($q) use ($destroyingCutoff) {
                    $q->where('status', DeploymentStatus::Destroying->value)
                        ->where('updated_at', '<', $destroyingCutoff);
                });
            })
            ->orderBy('updated_at')
            ->limit(self::MAX_PER_RUN)
            ->get();

        $volumes = app(DatasetVolumes::class);

        foreach ($stuck as $deployment) {
            $stuckStatus = $deployment->status;
            $stuckSince = $deployment->updated_at;

            // A start that outlived the container lock is judged by what Incus says about its container. An unclear
            // answer leaves the row alone until the next run.
            if ($deployment->status === DeploymentStatus::Starting) {
                $state = $volumes->instanceState($deployment->container_name);

                if ($state === null) {
                    continue;
                }

                if ($state === 'STOPPED') {
                    $this->markHibernated($deployment);

                    continue;
                }

                if (! $this->markFailed($deployment, $state)) {
                    continue;
                }
            }

            Log::channel('yak')->warning('Watchdog destroying stuck deployment', [
                'deployment_id' => $deployment->id,
                'status' => $stuckStatus->value,
                'container' => $deployment->container_name,
                'stuck_since' => $stuckSince?->toIso8601String(),
            ]);

            DestroyDeploymentJob::dispatch($deployment->id);
        }
    }

    /** Minutes after which a start counts as stuck: never less than the lifetime of the container lock. */
    private function startingMinutes(): int
    {
        return max((int) config('yak.deployments.stuck_starting_minutes'), (int) ceil(DeploymentContainerManager::LOCK_SECONDS / 60));
    }

    /** The container is stopped, so the start never got going: the next visit wakes the preview. */
    private function markHibernated(BranchDeployment $deployment): void
    {
        if (! $this->moveStuckStart($deployment, DeploymentStatus::Hibernated)) {
            return;
        }

        DeploymentLog::record($deployment, 'warning', 'lifecycle', 'Starting stopped before the container started; the next visit wakes the preview');
    }

    /**
     * A preview that never got past Starting failed, so it is recorded as Failed before it is
     * destroyed; the observer then reports it to preview repair like any other failed start. The destroy moves it to
     * Destroyed, and the waker builds a new preview at the next visit while the pull request is open. False when the
     * row moved on since it was read.
     */
    private function markFailed(BranchDeployment $deployment, string $state): bool
    {
        $reason = "watchdog: still starting after {$this->startingMinutes()} minutes and " . match ($state) {
            DatasetVolumes::GONE => 'its container is gone; open the preview again or ask for a rebuild',
            default => 'its container is ' . strtolower($state) . '; the start did not finish, so the preview was removed. Opening the preview again starts a new one while its pull request is open',
        };

        if (! $this->moveStuckStart($deployment, DeploymentStatus::Failed, ['failure_reason' => $reason])) {
            return false;
        }

        DeploymentLog::record($deployment, 'error', 'lifecycle', ucfirst($reason));

        return true;
    }

    /**
     * Moves a start that is still the one read before the slow `incus info` (status Starting, same updated_at) in one
     * update, and reports the change like the observer does for a saved one. False when another job moved it first.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function moveStuckStart(BranchDeployment $deployment, DeploymentStatus $status, array $attributes = []): bool
    {
        $previousChange = $deployment->updated_at;

        $written = BranchDeployment::query()->whereKey($deployment->id)
            ->where('status', DeploymentStatus::Starting->value)
            ->where('updated_at', $deployment->getRawOriginal('updated_at'))
            ->update(['status' => $status->value, 'updated_at' => now(), ...$attributes]);

        if ($written === 0) {
            return false;
        }

        $deployment->refresh();
        app(BranchDeploymentObserver::class)->statusChanged($deployment, DeploymentStatus::Starting, $previousChange);

        return true;
    }
}
