<?php

namespace Database\Factories;

use App\Enums\AutomationSuggestionState;
use App\Models\Automation;
use App\Models\AutomationSuggestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationSuggestion>
 */
class AutomationSuggestionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_id' => Automation::factory(),
            'setting' => 'runs_per_day',
            'from' => [4],
            'to' => [6],
            'why' => 'It hit the limit three days in a row.',
            'state' => AutomationSuggestionState::Open,
        ];
    }

    public function accepted(): static
    {
        return $this->state(fn (): array => ['state' => AutomationSuggestionState::Accepted, 'decided_at' => now()]);
    }

    public function dismissed(?string $reason = null): static
    {
        return $this->state(fn (): array => ['state' => AutomationSuggestionState::Dismissed, 'dismiss_reason' => $reason, 'decided_at' => now()]);
    }
}
