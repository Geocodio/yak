<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadSecret>
 */
class ThreadSecretFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'root_thread_id' => fn (array $attributes): int => (int) $attributes['thread_id'],
            'user_id' => User::factory(),
            'variable' => 'POSTMARK_TEST_KEY',
            'label' => 'Postmark test key',
            'source' => 'paste',
            'value' => 'real-key-123456',
            'hosts' => ['api.postmarkapp.com'],
            'audience' => 'person',
        ];
    }

    public function visible(): static
    {
        return $this->state(['hosts' => [], 'audience' => 'thread']);
    }
}
