<?php

namespace Database\Factories;

use App\Enums\FeedbackIntent;
use App\Models\PrTeammateReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrTeammateReview>
 */
class PrTeammateReviewFactory extends Factory
{
    protected $model = PrTeammateReview::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repo' => 'acme/widgets',
            'pr_number' => 42,
            'pr_url' => 'https://github.com/acme/widgets/pull/42',
            'github_review_id' => fake()->unique()->numberBetween(1_000, 999_999_999),
            'author_login' => fake()->userName(),
            'state' => 'commented',
            'body' => fake()->sentence(),
            'intent' => FeedbackIntent::Request,
            'commit_sha' => fake()->sha1(),
            'submitted_at' => now(),
        ];
    }
}
