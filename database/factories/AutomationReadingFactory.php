<?php

namespace Database\Factories;

use App\Models\Automation;
use App\Models\AutomationReading;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationReading>
 */
class AutomationReadingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_id' => Automation::factory(),
            'name' => 'open_issues',
            'value' => fake()->randomFloat(2, 0, 100),
        ];
    }
}
