<?php

namespace Database\Factories;

use App\Enums\ThreadAccessRequestStatus;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadAccessRequest>
 */
class ThreadAccessRequestFactory extends Factory
{
    protected $model = ThreadAccessRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory()->private(),
            'user_id' => User::factory(),
            'status' => ThreadAccessRequestStatus::Pending,
        ];
    }

    public function declined(): static
    {
        return $this->state(fn (): array => ['status' => ThreadAccessRequestStatus::Declined, 'decided_at' => now()]);
    }
}
