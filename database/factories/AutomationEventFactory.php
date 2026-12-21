<?php

namespace Database\Factories;

use App\Enums\AutomationEventKind;
use App\Models\Automation;
use App\Models\AutomationEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationEvent>
 */
class AutomationEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_id' => Automation::factory(),
            'kind' => AutomationEventKind::PullRequestMerged,
            'repository' => 'acme/widgets',
            'payload' => ['number' => 1],
            'dedupe_key' => fake()->unique()->sha1(),
            'trigger_depth' => 0,
        ];
    }
}
