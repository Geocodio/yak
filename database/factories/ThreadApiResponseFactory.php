<?php

namespace Database\Factories;

use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadApiResponse>
 */
class ThreadApiResponseFactory extends Factory
{
    protected $model = ThreadApiResponse::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_api_request_id' => ThreadApiRequest::factory(),
            'thread_id' => fn (array $attributes): int => (int) ThreadApiRequest::query()->whereKey($attributes['thread_api_request_id'])->value('thread_id'),
            'client_key' => fake()->uuid(),
            'sent_by' => ApiRequestSender::Person,
            'method' => 'GET',
            'path' => '/api/widgets',
            'parameters' => [],
            'headers' => [],
            'state' => ApiResponseState::Answered,
            'status' => 200,
            'response_headers' => '{"content-type":["application\/json"]}',
            'response_body' => '{"data":[]}',
            'body_bytes' => 11,
            'content_type' => 'application/json',
            'duration_ms' => 42,
            'sent_at' => now(),
            'finished_at' => now(),
        ];
    }

    public function inState(ApiResponseState $state): static
    {
        return $this->state(['state' => $state, 'status' => null, 'response_body' => null, 'finished_at' => null]);
    }
}
