<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadPlan>
 */
class ThreadPlanFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'headline' => 'Add the export in the API and the dashboard',
            'waits_for_approval' => false,
            'needs_joint_test' => false,
        ];
    }

    public function started(): static
    {
        return $this->state(fn (): array => [
            'started_at' => now(),
            'started_by_user_id' => User::factory(),
        ]);
    }
}
