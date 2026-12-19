<?php

namespace Database\Factories;

use App\Models\PrReview;
use App\Models\PrReviewFinding;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrReviewFinding>
 */
class PrReviewFindingFactory extends Factory
{
    protected $model = PrReviewFinding::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pr_review_id' => PrReview::factory(),
            'repo' => 'acme/api',
            'pr_number' => 42,
            'pr_url' => 'https://github.com/acme/api/pull/42',
            'round' => 1,
            'review_scope' => 'full',
            'source' => PrReviewFinding::SOURCE_FAST,
            'file_path' => 'app/Services/Example.php',
            'line_number' => fake()->numberBetween(1, 500),
            'severity' => 'should_fix',
            'category' => 'Correctness',
            'body' => fake()->sentence(),
            'is_suggestion' => false,
            'is_question' => false,
            'placement' => PrReviewFinding::PLACEMENT_BODY,
        ];
    }

    public function severity(string $severity): static
    {
        return $this->state(['severity' => $severity]);
    }

    public function placement(string $placement): static
    {
        return $this->state(['placement' => $placement]);
    }

    public function question(): static
    {
        return $this->state(['severity' => 'consider', 'is_question' => true]);
    }

    public function resolved(string $status = 'fixed'): static
    {
        return $this->state(['resolution_status' => $status]);
    }
}
