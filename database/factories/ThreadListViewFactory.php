<?php

namespace Database\Factories;

use App\Enums\ThreadListFilter;
use App\Models\ThreadListView;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadListView>
 */
class ThreadListViewFactory extends Factory
{
    protected $model = ThreadListView::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'filter' => ThreadListFilter::Everyone->value,
            'sources' => [],
            'starters' => [],
            'repos' => [],
            'is_shared' => false,
        ];
    }

    public function shared(): static
    {
        return $this->state(['is_shared' => true]);
    }
}
