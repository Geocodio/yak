<?php

namespace Database\Factories;

use App\Models\ReviewAddressItem;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewAddressItem>
 */
class ReviewAddressItemFactory extends Factory
{
    protected $model = ReviewAddressItem::class;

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
            'item_key' => 'finding:' . fake()->unique()->numberBetween(1, 999_999),
            'kind' => ReviewAddressItem::KIND_FINDING,
            'source' => 'yak',
            'severity' => 'should_fix',
            'file_path' => 'app/Services/Example.php',
            'line_number' => 12,
            'summary' => fake()->sentence(),
            'status' => 'queued',
        ];
    }
}
