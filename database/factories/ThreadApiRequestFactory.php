<?php

namespace Database\Factories;

use App\Enums\ApiRequestSender;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadApiRequest>
 */
class ThreadApiRequestFactory extends Factory
{
    protected $model = ThreadApiRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'app' => 'default',
            'name' => 'List widgets',
            'created_by' => ApiRequestSender::Person,
        ];
    }

    public function byYak(): static
    {
        return $this->state(['created_by' => ApiRequestSender::Yak]);
    }
}
