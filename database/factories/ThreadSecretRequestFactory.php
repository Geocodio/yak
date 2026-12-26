<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadSecretRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadSecretRequest>
 */
class ThreadSecretRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'user_id' => User::factory(),
            'variable' => 'POSTMARK_TEST_KEY',
            'label' => 'Postmark',
            'reason' => 'send one test email and check the bounce webhook',
            'hosts' => ['api.postmarkapp.com'],
            'also' => [],
            'state' => 'open',
        ];
    }

    public function visible(): static
    {
        return $this->state(['hosts' => [], 'visible_because' => 'a database password goes straight to the database']);
    }
}
