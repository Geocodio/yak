<?php

namespace Database\Factories;

use App\Models\ReviewAddressRound;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewAddressRound>
 */
class ReviewAddressRoundFactory extends Factory
{
    protected $model = ReviewAddressRound::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'repo' => 'acme/widgets',
            'pr_number' => 42,
            'pr_url' => 'https://github.com/acme/widgets/pull/42',
            'tier' => 'careful',
            'state' => 'requested',
        ];
    }
}
