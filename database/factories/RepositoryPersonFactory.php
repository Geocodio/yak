<?php

namespace Database\Factories;

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepositoryPerson>
 */
class RepositoryPersonFactory extends Factory
{
    protected $model = RepositoryPerson::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repository_id' => Repository::factory()->state(['people_read_at' => now()]),
            'github_id' => fake()->unique()->numberBetween(10_000, 9_999_999),
            'permission' => RepositoryPermission::Write,
        ];
    }
}
