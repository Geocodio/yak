<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadParticipant>
 */
class ThreadParticipantFactory extends Factory
{
    protected $model = ThreadParticipant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'user_id' => User::factory(),
            'position' => 1,
            'first_acted_at' => now(),
        ];
    }
}
