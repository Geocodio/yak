<?php

namespace Database\Factories;

use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadConnectionUse>
 */
class ThreadConnectionUseFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'root_thread_id' => Thread::factory(),
            'connection_id' => Connection::factory(),
            'created_at' => now(),
        ];
    }
}
