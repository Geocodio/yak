<?php

namespace Database\Factories;

use App\Enums\AutomationTrigger;
use App\Models\Automation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Automation>
 */
class AutomationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true),
            'prompt' => 'Look at the weekly report and tell me what changed.',
            'trigger' => AutomationTrigger::Time,
            'schedule' => ['every' => 'day', 'at' => '08:00'],
            'timezone' => 'UTC',
            'tell_user_ids' => [],
            'allowed_writes' => [],
            'daily_limit' => 4,
            'is_active' => false,
            'is_draft' => true,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['is_active' => true, 'is_draft' => false, 'next_run_at' => now()->addHour()]);
    }

    public function time(): static
    {
        return $this->state(fn (): array => ['trigger' => AutomationTrigger::Time, 'schedule' => ['every' => 'day', 'at' => '08:00'], 'check' => null, 'call_token_hash' => null]);
    }

    public function call(): static
    {
        return $this->state(fn (): array => ['trigger' => AutomationTrigger::Call, 'schedule' => null, 'next_run_at' => null, 'call_token_hash' => hash('sha256', 'example-token')]);
    }

    public function event(): static
    {
        return $this->state(fn (): array => ['trigger' => AutomationTrigger::Event, 'schedule' => null, 'next_run_at' => null, 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'day', 'filters' => []]]);
    }

    public function check(): static
    {
        return $this->state(fn (): array => ['trigger' => AutomationTrigger::Check, 'schedule' => null, 'check' => ['connectionId' => 1, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 5]]]);
    }
}
