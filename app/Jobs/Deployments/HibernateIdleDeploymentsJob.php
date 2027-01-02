<?php

namespace App\Jobs\Deployments;

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Observers\BranchDeploymentObserver;
use App\Services\DeploymentContainerManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class HibernateIdleDeploymentsJob implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue('yak-deployments');
    }

    public function handle(DeploymentContainerManager $manager): void
    {
        // The running set is bounded by running_cap (default 6), so resolving
        // each deployment's effective TTL in PHP is cheap and keeps the
        // per-deployment logic in one place (BranchDeployment::effectiveIdleMinutes).
        BranchDeployment::query()
            ->where('status', DeploymentStatus::Running->value)
            ->get()
            ->filter(function (BranchDeployment $deployment): bool {
                if ($deployment->last_accessed_at === null) {
                    return true;
                }

                return $deployment->last_accessed_at
                    ->lt(now()->subMinutes($deployment->effectiveIdleMinutes()));
            })
            ->each(function (BranchDeployment $deployment) use ($manager): void {
                try {
                    $manager->stop($deployment);
                    $this->markHibernated($deployment);
                } catch (\Throwable $e) {
                    Log::warning('Idle hibernation failed', [
                        'deployment_id' => $deployment->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }

    /**
     * The stop is slow, so a destroy or rebuild may have moved the row meanwhile. One update that only matches a
     * running row never writes over that, and the change is reported like the observer does for a saved one.
     */
    private function markHibernated(BranchDeployment $deployment): void
    {
        $previousChange = $deployment->updated_at;

        $written = BranchDeployment::query()->whereKey($deployment->id)
            ->where('status', DeploymentStatus::Running->value)
            ->update(['status' => DeploymentStatus::Hibernated->value]);

        if ($written === 0) {
            return;
        }

        $deployment->refresh();
        app(BranchDeploymentObserver::class)->statusChanged($deployment, DeploymentStatus::Running, $previousChange);
    }
}
