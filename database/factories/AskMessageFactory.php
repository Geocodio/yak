<?php

namespace Database\Factories;

use App\Enums\AskMessageState;
use App\Models\AskMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AskMessage>
 */
class AskMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'state' => AskMessageState::Waiting,
            'question' => fake()->sentence(),
            'asked_at_ms' => AskMessage::nowInMilliseconds(),
        ];
    }

    public function answered(string $answer = 'The answer.'): static
    {
        return $this->state(['state' => AskMessageState::Answered, 'answer' => $answer, 'finished_at' => now()]);
    }
}
