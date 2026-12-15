<?php

namespace App\Jobs\Deployments;

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Services\Datasets\DatasetVolumes;
use App\Services\DeploymentContainerManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class WatchdogStuckDeploymentsJob implements ShouldQueue
{
    use Queueable;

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
            ->get();

        $volumes = app(DatasetVolumes::class);

        foreach ($stuck as $deployment) {
            $state = null;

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
            }

            Log::channel('yak')->warning('Watchdog destroying stuck deployment', [
                'deployment_id' => $deployment->id,
                'status' => $deployment->status->value,
                'container' => $deployment->container_name,
                'stuck_since' => $deployment->updated_at?->toIso8601String(),
            ]);

            if ($deployment->status === DeploymentStatus::Starting) {
                $this->markFailed($deployment, $state);
            }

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
        $deployment->status = DeploymentStatus::Hibernated;
        $deployment->save();

        DeploymentLog::record($deployment, 'warning', 'lifecycle', 'Starting stopped before the container started; the next visit wakes the preview');
    }

    /**
     * A preview that never got past Starting failed, so it is recorded as Failed before it is
     * destroyed; the observer then reports it to preview repair like any other failed start.
     */
    private function markFailed(BranchDeployment $deployment, ?string $state): void
    {
        $reason = "watchdog: still starting after {$this->startingMinutes()} minutes and " . match ($state) {
            DatasetVolumes::GONE => 'its container is gone; open the preview again or ask for a rebuild',
            default => 'its container is ' . strtolower((string) $state) . '; a person needs to look at it',
        };

        $deployment->status = DeploymentStatus::Failed;
        $deployment->failure_reason = $reason;
        $deployment->save();

        DeploymentLog::record($deployment, 'error', 'lifecycle', ucfirst($reason));
    }
}
