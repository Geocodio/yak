<?php

namespace App\Services\Automations\Steps;

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\Repository;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The previews of a repository that failed lately and that nobody investigated at their current commit.
 */
class PreviewFailedStep implements CodeStep
{
    public function name(): string
    {
        return 'preview_failed';
    }

    public function label(): string
    {
        return 'Previews that failed';
    }

    public function defaults(): array
    {
        return ['within_hours' => 24, 'limit' => 3];
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $settings += $this->defaults();

        $deployments = BranchDeployment::query()->where('repository_id', $repository->id)->where('status', DeploymentStatus::Failed)
            ->where('updated_at', '>=', now()->subHours(max(1, (int) $settings['within_hours'])))->latest('updated_at')->limit(max(1, (int) $settings['limit']))->get();

        return array_values($deployments
            ->reject(fn (BranchDeployment $deployment): bool => self::wasInvestigated($deployment, $deployment->current_commit_sha))
            ->map(fn (BranchDeployment $deployment): WorkItem => new WorkItem("preview-failed:{$deployment->id}", "The preview for {$deployment->branch_name} failed", route('deployments.show', $deployment), array_filter([
                'deployment_id' => $deployment->id,
                'branch_name' => $deployment->branch_name,
                'pr_number' => $deployment->pr_number,
                'head_sha' => $deployment->current_commit_sha,
                'failure_reason' => $deployment->failure_reason,
            ])))->all());
    }

    /**
     * Whether the preview was already looked at when it was at this commit.
     */
    public static function wasInvestigated(BranchDeployment $deployment, ?string $headSha): bool
    {
        return $headSha !== null && DB::table('preview_repair_deployments')
            ->where('branch_deployment_id', $deployment->id)
            ->where('head_sha', $headSha)
            ->exists();
    }
}
