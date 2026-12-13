<?php

namespace Database\Factories;

use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadPlanPart>
 */
class ThreadPlanPartFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_plan_id' => ThreadPlan::factory(),
            'key' => fake()->unique()->slug(2),
            'position' => 1,
            'name' => fake()->unique()->slug(2),
            'title' => fake()->sentence(4),
            'repo' => 'acme/app',
            'brief' => fake()->paragraph(),
            'merge_after' => [],
        ];
    }
}
