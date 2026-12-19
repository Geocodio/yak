<?php

namespace Database\Factories;

use App\Enums\AutomationDraftState;
use App\Models\Automation;
use App\Models\AutomationDraft;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationDraft>
 */
class AutomationDraftFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_id' => Automation::factory(),
            'kind' => 'fix',
            'title' => fake()->sentence(4),
            'key' => fake()->unique()->slug(2),
            'payload' => ['what' => 'Fix the flaky test.'],
            'state' => AutomationDraftState::Waiting,
            'expires_at' => now()->addDays(7),
        ];
    }

    public function started(): static
    {
        return $this->state(fn (): array => ['state' => AutomationDraftState::Started, 'decided_at' => now()]);
    }

    public function skipped(?string $reason = null): static
    {
        return $this->state(fn (): array => ['state' => AutomationDraftState::Skipped, 'skip_reason' => $reason, 'decided_at' => now()]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['state' => AutomationDraftState::Expired, 'expires_at' => now()->subDay(), 'decided_at' => now()]);
    }
}
