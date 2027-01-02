<?php

namespace App\Jobs\Deployments;

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Services\DeploymentContainerManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class DeployBranchJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $deploymentId)
    {
        $this->onQueue('yak-deployments');
    }

    public function handle(DeploymentContainerManager $manager): void
    {
        $deployment = BranchDeployment::findOrFail($this->deploymentId);

        // A PR closed and reopened in quick succession queues this job while
        // the teardown is still running. Wait for the teardown to finish, then
        // bring the destroyed row back to Pending so it can deploy again --
        // unless the PR was closed again or deployments were turned off.
        $isTornDown = in_array($deployment->status, [DeploymentStatus::Destroying, DeploymentStatus::Destroyed], true);

        if ($isTornDown && ! $deployment->isRedeployable()) {
            return;
        }

        if ($deployment->status === DeploymentStatus::Destroying) {
            self::dispatch($deployment->id)->delay(now()->addSeconds(30));

            return;
        }

        if ($deployment->status === DeploymentStatus::Destroyed) {
            $this->resetForRedeploy($deployment);
        }

        $this->takePushedCommit($deployment);

        try {
            $deployment->status = DeploymentStatus::Starting;
            $deployment->save();

            DeploymentLog::record($deployment, 'info', 'lifecycle', 'Cloning template snapshot');
            $manager->createFromTemplate($deployment);

            if ($deployment->isBeingTornDown()) {
                $manager->destroy($deployment);
                DeploymentLog::record($deployment, 'info', 'lifecycle', 'Destroyed while it was starting; its container was removed');

                return;
            }

            DeploymentLog::record($deployment, 'info', 'lifecycle', 'Starting container');
            $manager->start($deployment, $deployment->current_commit_sha);

            if (! $deployment->moveUnlessTornDown(DeploymentStatus::Running, ['last_accessed_at' => now()])) {
                $manager->destroy($deployment);
                DeploymentLog::record($deployment, 'info', 'lifecycle', 'Destroyed while it was starting; its container was removed');

                return;
            }

            DeploymentLog::record($deployment, 'info', 'lifecycle', 'Deployment ready');
        } catch (\Throwable $e) {
            if (! $deployment->moveUnlessTornDown(DeploymentStatus::Failed, ['failure_reason' => 'deploy: ' . $e->getMessage()])) {
                return;
            }

            DeploymentLog::record($deployment, 'error', 'lifecycle', 'Deploy failed: ' . $e->getMessage());

            throw $e;
        }
    }

    /**
     * Deploys a commit that was pushed while the deployment was pending directly. A push that lands during this update
     * stays stored, and is applied when the start ends.
     */
    private function takePushedCommit(BranchDeployment $deployment): void
    {
        $pushedCommit = $deployment->refresh()->pushed_commit_sha;

        if ($pushedCommit !== null) {
            BranchDeployment::query()->whereKey($deployment->id)->where('pushed_commit_sha', $pushedCommit)
                ->update(['current_commit_sha' => $pushedCommit, 'pushed_commit_sha' => null]);
            $deployment->refresh();
        }
    }

    /**
     * Destroyed is a final state, so the reset bypasses the state machine with
     * a raw update -- same pattern as DestroyDeploymentJob. The old container
     * is gone, so the row gets a fresh container name and the current template.
     */
    private function resetForRedeploy(BranchDeployment $deployment): void
    {
        BranchDeployment::query()->where('id', $deployment->id)->update(self::redeployAttributes($deployment));

        $deployment->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public static function redeployAttributes(BranchDeployment $deployment): array
    {
        return [
            'status' => DeploymentStatus::Pending->value,
            'container_name' => 'deploy-' . Str::lower((string) Str::ulid()),
            'template_version' => max(1, $deployment->repository->current_template_version ?? 0),
            'dirty' => false,
            'pushed_commit_sha' => null,
            'failure_reason' => null,
            'last_accessed_at' => null,
        ];
    }
}
