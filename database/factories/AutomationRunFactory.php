<?php

namespace Database\Factories;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationRun>
 */
class AutomationRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_id' => Automation::factory(),
            'reason' => AutomationRunReason::Time,
            'state' => AutomationRunState::Running,
            'started_at' => now(),
        ];
    }

    public function quiet(): static
    {
        return $this->state(fn (): array => ['state' => AutomationRunState::Quiet, 'finished_at' => now()]);
    }

    public function result(): static
    {
        return $this->state(fn (): array => ['state' => AutomationRunState::Result, 'headline' => 'Invites rose by a fifth', 'finished_at' => now()]);
    }
}
