<?php

namespace Database\Factories;

use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrReviewCandidate>
 */
class PrReviewCandidateFactory extends Factory
{
    protected $model = PrReviewCandidate::class;

    public function definition(): array
    {
        return [
            'pr_review_id' => PrReview::factory(),
            'yak_task_id' => fn (array $attributes) => PrReview::withoutGlobalScopes()->whereKey($attributes['pr_review_id'])->value('yak_task_id') ?? YakTask::factory(),
            'pr_review_comment_id' => null,
            'source' => 'specialist',
            'raised_by' => ['logic'],
            'file_path' => 'app/Services/Example.php',
            'line_number' => fake()->numberBetween(1, 500),
            'severity' => fake()->randomElement(['must_fix', 'should_fix', 'consider']),
            'category' => fake()->randomElement(['Correctness', 'Security', 'Data', 'Compatibility', 'Tests', 'Performance', 'Conventions']),
            'claim' => fake()->sentence(),
            'failure_scenario' => fake()->sentence(),
            'outcome' => 'traced',
            'evidence' => fake()->sentence(),
            'placement' => 'inline',
        ];
    }

    public function reproduced(): static
    {
        return $this->state(fn (): array => [
            'outcome' => 'reproduced',
            'proof_command' => 'php artisan test --filter=Example',
            'proof_output' => 'FAILED: expected 1, got 2',
        ]);
    }

    public function refuted(): static
    {
        return $this->state(fn (): array => ['outcome' => 'refuted', 'placement' => 'none']);
    }

    public function unproven(): static
    {
        return $this->state(fn (): array => ['outcome' => 'unproven', 'placement' => 'question', 'question' => fake()->sentence() . '?']);
    }
}
