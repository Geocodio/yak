<?php

namespace Database\Factories;

use App\Enums\AutomationEffectKind;
use App\Models\Automation;
use App\Models\AutomationEffect;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationEffect>
 */
class AutomationEffectFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_id' => Automation::factory(),
            'kind' => AutomationEffectKind::ThreadStarted,
            'subject_type' => 'thread',
            'subject_ref' => fake()->bothify('????????'),
            'detail' => [],
            'can_undo' => false,
        ];
    }

    public function undoable(): static
    {
        return $this->state(fn (): array => ['can_undo' => true]);
    }

    public function undone(): static
    {
        return $this->state(fn (): array => ['can_undo' => true, 'undone_at' => now()]);
    }
}
