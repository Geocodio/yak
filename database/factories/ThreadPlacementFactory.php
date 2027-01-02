<?php

namespace Database\Factories;

use App\Enums\PlacementReason;
use App\Models\Thread;
use App\Models\ThreadPlacement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadPlacement>
 */
class ThreadPlacementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'server' => 'runner-1',
            'reason' => PlacementReason::LeastFull,
            'compared' => [
                ['server' => 'local', 'awake' => 4, 'cap' => 10, 'cpu' => 25, 'memory' => 50, 'full' => 50, 'result' => 'Fuller'],
                ['server' => 'runner-1', 'awake' => 3, 'cap' => 10, 'cpu' => 18, 'memory' => 31, 'full' => 31, 'result' => 'Chosen'],
            ],
        ];
    }
}
