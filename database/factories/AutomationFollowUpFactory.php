<?php

namespace Database\Factories;

use App\Models\Automation;
use App\Models\AutomationFollowUp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationFollowUp>
 */
class AutomationFollowUpFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_id' => Automation::factory(),
            'why' => fake()->sentence(),
            'due_at' => now()->addDays(3),
        ];
    }
}
