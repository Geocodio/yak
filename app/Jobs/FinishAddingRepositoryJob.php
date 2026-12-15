<?php

namespace App\Jobs;

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Models\Repository;
use App\Services\Repositories\InstallationRepositories;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * The GitHub calls that follow adding a repository, kept out of the request that adds a whole batch:
 * the CI system when the page could not detect it, the visibility, and the review of the open pull requests.
 */
class FinishAddingRepositoryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public int $repositoryId,
        public bool $detectCiSystem,
        public bool $reviewOpenPullRequests,
    ) {}

    public function handle(InstallationRepositories $installation, RepositoryVisibility $visibility, ApplyPrReviewToOpenPulls $applyPrReview): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository === null) {
            return;
        }

        if ($this->detectCiSystem) {
            $repository->update(['ci_system' => $installation->detectCiSystem((string) $repository->github_full_name)]);
        }

        try {
            $visibility->ensureKnown($repository);
        } catch (\Throwable $e) {
            Log::warning('FinishAddingRepositoryJob: could not read the visibility', ['repository' => $repository->slug, 'error' => $e->getMessage()]);
        }

        if ($this->reviewOpenPullRequests) {
            try {
                $applyPrReview($repository);
            } catch (\Throwable $e) {
                Log::warning('FinishAddingRepositoryJob: could not queue reviews for the open pull requests', ['repository' => $repository->slug, 'error' => $e->getMessage()]);
            }
        }
    }
}
