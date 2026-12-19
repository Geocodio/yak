<?php

namespace Database\Factories;

use App\Models\ArmedMerge;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArmedMerge>
 */
class ArmedMergeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'thread_repository_id' => fn (array $attributes) => ThreadRepository::factory()->withPullRequest(7)->create(['thread_id' => $attributes['thread_id']]),
            'user_id' => User::factory(),
            'source' => 'menu',
            'head_sha' => 'abc123def',
            'method' => null,
            'state' => 'armed',
            'armed_at' => now(),
        ];
    }

    public function paused(string $reason = 'comment'): static
    {
        return $this->state(['state' => 'paused', 'reason' => $reason, 'detail' => ['author' => 'sam', 'excerpt' => 'Can we keep this?', 'url' => null]]);
    }
}
