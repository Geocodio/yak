<?php

namespace Database\Factories;

use App\Enums\ReviewSkipCode;
use App\Models\PrReviewSkip;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrReviewSkip>
 */
class PrReviewSkipFactory extends Factory
{
    protected $model = PrReviewSkip::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repo' => 'acme/widgets',
            'pr_number' => 42,
            'pr_url' => 'https://github.com/acme/widgets/pull/42',
            'head_sha' => fake()->sha1(),
            'code' => ReviewSkipCode::Draft->value,
            'reason' => ReviewSkipCode::Draft->label(),
            'skipped_at' => now(),
        ];
    }
}
