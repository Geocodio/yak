<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadSnooze;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadSnooze>
 */
class ThreadSnoozeFactory extends Factory
{
    protected $model = ThreadSnooze::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'thread_id' => Thread::factory(),
            'snoozed_until' => now()->addDays(3),
        ];
    }
}
