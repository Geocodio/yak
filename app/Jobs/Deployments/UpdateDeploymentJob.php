<?php

namespace App\Jobs\Deployments;

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Services\DeploymentContainerManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class UpdateDeploymentJob implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 2;

    public function __construct(public int $deploymentId, public string $commitSha)
    {
        $this->onQueue('yak-deployments');
    }

    /**
     * A push to a pull request branch arrives as both a `push` and a `synchronize` webhook, so two
     * refreshes of one container are queued together. Run concurrently, their `git fetch` calls fail
     * to lock the same refs; the second waits for the first instead.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("deployment-refresh:{$this->deploymentId}"))->releaseAfter(15)->expireAfter(960)];
    }

    /** A job released while it waits for another refresh is not a failure; only thrown exceptions count against maxExceptions. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(DeploymentContainerManager $manager): void
    {
        $deployment = BranchDeployment::findOrFail($this->deploymentId);

        if ($this->rememberDuringStart($deployment)) {
            return;
        }

        if ($deployment->status === DeploymentStatus::Running) {
            DeploymentLog::record($deployment, 'info', 'lifecycle', "Refreshing to {$this->commitSha}");

            // A failed refresh leaves the preview running on its previous
            // commit, so it is reported here rather than through a status change.
            try {
                $manager->applyCheckoutRefresh($deployment, $this->commitSha);
            } catch (\Throwable $e) {
                ReportPreviewFailureJob::dispatch($deployment->id, $e->getMessage(), $this->commitSha);

                throw $e;
            }

            return;
        }

        if ($deployment->status === DeploymentStatus::Hibernated) {
            $deployment->update([
                'dirty' => true,
                'current_commit_sha' => $this->commitSha,
            ]);
            DeploymentLog::record($deployment, 'info', 'lifecycle', "Marked dirty at {$this->commitSha} (hibernated — refresh on wake)");

            return;
        }

        // A push arrives as two jobs. Only the one that moves the row out of Failed queues the rebuild: two rebuilds at once
        // would delete and create the same container.
        $isClaimed = BranchDeployment::query()->whereKey($deployment->id)
            ->where('status', DeploymentStatus::Failed->value)
            ->update(['status' => DeploymentStatus::Starting->value, 'current_commit_sha' => $this->commitSha]) === 1;

        if ($isClaimed) {
            DeploymentLog::record($deployment, 'info', 'lifecycle', "Retrying failed deployment at {$this->commitSha}");
            RebuildDeploymentJob::dispatch($deployment->id);
        }
    }

    /**
     * Stores the commit on a preview that is pending or starting, for the job that starts it to pick up. One conditional
     * update, so a start that ends at this moment either sees the commit or leaves the refresh to this job. It goes past
     * Eloquent to keep updated_at, by which the watchdog measures how long a start takes.
     */
    private function rememberDuringStart(BranchDeployment $deployment): bool
    {
        $written = BranchDeployment::query()->whereKey($deployment->id)
            ->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Starting->value])
            ->toBase()
            ->update(['dirty' => true, 'current_commit_sha' => $this->commitSha]);

        $deployment->refresh();

        if ($written === 0) {
            return false;
        }

        DeploymentLog::record($deployment, 'info', 'lifecycle', "Marked dirty at {$this->commitSha} (not started yet, refresh when it runs)");

        return true;
    }
}
