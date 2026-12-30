<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => ucfirst(implode(' ', (array) fake()->unique()->words(3))), 'created_by_user_id' => User::factory()];
    }

    public function closed(string $reason = 'person'): static
    {
        return $this->state(['closed_at' => now(), 'close_reason' => $reason]);
    }

    public function inLinear(string $id = 'linear-project-1', string $statusType = 'started'): static
    {
        return $this->state(fn (array $attributes): array => ['linear_project_id' => $id, 'linear_name' => $attributes['name'], 'linear_url' => "https://linear.app/acme/project/{$id}", 'linear_status_type' => $statusType]);
    }
}
