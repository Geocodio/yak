<?php

namespace Database\Factories;

use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Models\Thread;
use App\Models\ThreadDecision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Read-side tests only: write-side tests go through the routes the product calls.
 *
 * @extends Factory<ThreadDecision>
 */
class ThreadDecisionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'first_name' => 'Priya Nair',
            'first_text' => 'Group the board by stage.',
            'first_is_done' => true,
            'second_name' => 'Jonas Lund',
            'second_text' => 'Group the board by owner.',
            'reason' => 'Both change how the board is grouped.',
            'output_kind' => 'code',
            'state' => DecisionState::Open,
        ];
    }

    public function variants(): static
    {
        return $this->state(fn (): array => ['output_kind' => 'shared_file', 'state' => DecisionState::Variants, 'choice' => DecisionChoice::Both, 'decided_at' => now()]);
    }

    public function settled(): static
    {
        return $this->state(fn (): array => ['state' => DecisionState::Settled, 'choice' => DecisionChoice::Second, 'decided_at' => now(), 'pick' => DecisionPick::A, 'picked_at' => now()]);
    }
}
