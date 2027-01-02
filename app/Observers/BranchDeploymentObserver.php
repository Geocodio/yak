<?php

namespace App\Observers;

use App\Enums\DeploymentStatus;
use App\Facades\Telemetry;
use App\Jobs\Deployments\ReportPreviewFailureJob;
use App\Models\BranchDeployment;
use App\Models\ReviewCopy;
use App\Services\DeploymentGitHubSync;
use Illuminate\Support\Facades\Log;

class BranchDeploymentObserver
{
    public function __construct(private readonly DeploymentGitHubSync $sync) {}

    public function updated(BranchDeployment $deployment): void
    {
        if (! $deployment->wasChanged('status')) {
            return;
        }

        $original = $deployment->getOriginal('status');
        $from = $original instanceof DeploymentStatus ? $original : DeploymentStatus::tryFrom((string) $original);

        $this->statusChanged($deployment, $from, $deployment->getOriginal('updated_at'));
    }

    /**
     * Records a status change and mirrors it to GitHub.
     *
     * Jobs that move a deployment past the state machine with a raw update
     * call this directly, so their transitions are seen like any other.
     * Duration is how long the previous status lasted, so time-to-ready
     * (starting -> running) and time hibernated fall out of the same event.
     */
    public function statusChanged(BranchDeployment $deployment, ?DeploymentStatus $from, mixed $previousChange): void
    {
        Telemetry::record('deployment.status_changed', [
            'from' => $from?->value,
            'to' => $deployment->status->value,
            'pr_number' => $deployment->pr_number,
            'long_lived' => (bool) $deployment->long_lived,
            'failure_reason' => $deployment->status === DeploymentStatus::Failed
                ? mb_substr((string) $deployment->failure_reason, 0, 200)
                : null,
        ], repo: $deployment->repository->slug, durationMs: $previousChange !== null
            ? max(0, now()->getTimestampMs() - now()->parse($previousChange)->getTimestampMs())
            : null, subject: $deployment);

        // One person's copy is not a preview of the team: GitHub and the failure reports never hear of it.
        if ($deployment instanceof ReviewCopy) {
            return;
        }

        try {
            $this->sync->sync($deployment, $deployment->status);
        } catch (\Throwable $e) {
            Log::warning('BranchDeployment GitHub sync failed', [
                'deployment_id' => $deployment->id,
                'new_status' => $deployment->status->value,
                'error' => $e->getMessage(),
            ]);
        }

        if ($deployment->status === DeploymentStatus::Failed) {
            try {
                // A push can store another commit before the report runs, so it carries the one that failed.
                ReportPreviewFailureJob::dispatch($deployment->id, commitSha: $deployment->current_commit_sha);
            } catch (\Throwable $e) {
                Log::warning('Preview failure report was not queued', [
                    'deployment_id' => $deployment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
