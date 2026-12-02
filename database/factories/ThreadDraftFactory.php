<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadDraft>
 */
class ThreadDraftFactory extends Factory
{
    protected $model = ThreadDraft::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'thread_id' => Thread::factory(),
            'body' => fake()->sentence(),
        ];
    }
}
