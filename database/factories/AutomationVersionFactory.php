<?php

namespace Database\Factories;

use App\Models\Automation;
use App\Models\AutomationVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationVersion>
 */
class AutomationVersionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $card = ['name' => 'Weekly look', 'prompt' => 'Look at the weekly report and tell me what changed.'];

        return [
            'automation_id' => Automation::factory(),
            'number' => 1,
            'card' => $card,
            'card_hash' => sha1((string) json_encode($card)),
            'consent_hash' => sha1((string) json_encode($card['prompt'])),
        ];
    }

    public function number(int $number): static
    {
        return $this->state(fn (): array => ['number' => $number, 'parent_number' => $number > 1 ? $number - 1 : null]);
    }
}
