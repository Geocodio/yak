<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\DeploymentStatus;
use App\Events\RepositoryBecamePublic;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Models\BranchDeployment;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewCopies;

/**
 * A preview that runs when its repo becomes public still holds the shared variables in its processes. Every preview
 * of the repo is taken down by the usual destroy job, one job each so a failure holds up no other, and the next
 * visit or push builds a clean one.
 */
class DestroyPreviewsOfPublicRepo
{
    public function handle(RepositoryBecamePublic $event): void
    {
        BranchDeployment::query()->withoutGlobalScopes()->whereNull('review_user_id')->whereNull('review_side')
            ->where('repository_id', $event->repository->id)
            ->whereNotIn('status', [DeploymentStatus::Destroyed->value, DeploymentStatus::Destroying->value])
            ->pluck('id')
            ->each(fn (int $id) => DestroyDeploymentJob::dispatch($id));

        app(ReviewCopies::class)->removeForRepository($event->repository);
        app(ReviewBuilds::class)->removeForRepository($event->repository);
    }
}
