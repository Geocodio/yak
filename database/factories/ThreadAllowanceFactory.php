<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadAllowance>
 */
class ThreadAllowanceFactory extends Factory
{
    protected $model = ThreadAllowance::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'scope' => 'Push to branches that start with yak/',
            'user_id' => User::factory(),
        ];
    }
}
