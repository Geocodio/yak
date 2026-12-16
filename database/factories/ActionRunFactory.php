<?php

namespace Database\Factories;

use App\Models\ActionRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActionRun>
 */
class ActionRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subject_type' => (new User)->getMorphClass(),
            'subject_id' => User::factory(),
            'kind' => 'open-pull-request',
            'status' => 'pending',
            'heartbeat_at' => now(),
        ];
    }

    public function done(): static
    {
        return $this->state(['status' => 'done', 'finished_at' => now()]);
    }

    public function failed(string $message = 'It did not work.'): static
    {
        return $this->state(['status' => 'failed', 'message' => $message, 'finished_at' => now()]);
    }
}
