<?php

namespace Database\Factories;

use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadConnectionRequest>
 */
class ThreadConnectionRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'connection_id' => Connection::factory(),
            'kind' => 'sign_in',
            'state' => 'open',
        ];
    }
}
