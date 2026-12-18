<?php

namespace Database\Factories;

use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrReviewRating>
 */
class PrReviewRatingFactory extends Factory
{
    protected $model = PrReviewRating::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pr_review_finding_id' => PrReviewFinding::factory(),
            'user_id' => User::factory(),
            'value' => 'up',
            'github_status' => 'yak_only',
        ];
    }

    public function down(?string $reason = null): static
    {
        return $this->state(['value' => 'down', 'reason' => $reason]);
    }
}
