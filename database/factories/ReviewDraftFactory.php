<?php

namespace Database\Factories;

use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewDraft>
 */
class ReviewDraftFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'repository_id' => Repository::factory(), 'number' => fake()->numberBetween(1, 5000)];
    }
}
