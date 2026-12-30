<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectDecision>
 */
class ProjectDecisionFactory extends Factory
{
    protected $model = ProjectDecision::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['project_id' => Project::factory(), 'user_id' => User::factory(), 'text' => fake()->sentence()];
    }
}
