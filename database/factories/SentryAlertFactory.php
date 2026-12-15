<?php

namespace Database\Factories;

use App\Models\Repository;
use App\Models\SentryAlert;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SentryAlert>
 */
class SentryAlertFactory extends Factory
{
    protected $model = SentryAlert::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repository_id' => Repository::factory(),
            'project_slug' => fake()->unique()->slug(2),
            'workflow_id' => (string) fake()->unique()->numberBetween(1000, 999999),
            'status' => 'active',
            'synced_at' => now(),
        ];
    }
}
