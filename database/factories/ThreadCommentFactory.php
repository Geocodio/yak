<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadComment>
 */
class ThreadCommentFactory extends Factory
{
    protected $model = ThreadComment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'author_user_id' => User::factory(),
            'author_name' => fake()->name(),
            'body' => fake()->sentence(),
            'mentions' => [],
        ];
    }
}
