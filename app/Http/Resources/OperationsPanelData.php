<?php

namespace App\Http\Resources;

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\Observation;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use App\Services\ReviewTuning\ReviewTuningSuggestions;

/**
 * The live counts in the list of Settings, and of Observations in the phone's drawer.
 */
final class OperationsPanelData
{
    /**
     * @return array{
     *     counts: array{repositories: int, deployments: int, prReviews: int, observations: int},
     *     deploymentsRunning: int,
     *     prReviewsOpen: int,
     *     observationsNew: int,
     *     tuningSuggestions: int,
     * }
     *
     * `tuningSuggestions` is how many suggestions of the weekly "Tune PR reviews" check wait for an answer; only an
     * admin sees a number, because only an admin can answer.
     */
    public static function for(?User $viewer = null): array
    {
        return [
            'counts' => [
                'repositories' => Repository::selectable()->count(),
                'deployments' => BranchDeployment::query()->whereIn('status', [
                    DeploymentStatus::Pending->value,
                    DeploymentStatus::Starting->value,
                    DeploymentStatus::Running->value,
                    DeploymentStatus::Hibernated->value,
                    DeploymentStatus::Failed->value,
                ])->count(),
                'prReviews' => PrReview::query()->count(),
                'observations' => Observation::query()->count(),
            ],
            'deploymentsRunning' => BranchDeployment::query()->where('status', DeploymentStatus::Running->value)->count(),
            'prReviewsOpen' => PrReview::query()->whereNull('dismissed_at')->whereNull('pr_closed_at')->count(),
            'observationsNew' => Observation::query()->where('created_at', '>=', now()->subDay())->count(),
            'tuningSuggestions' => $viewer?->isAdmin() === true ? app(ReviewTuningSuggestions::class)->visible()->new()->count() : 0,
        ];
    }
}
