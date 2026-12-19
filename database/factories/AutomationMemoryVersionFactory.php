<?php

namespace Database\Factories;

use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationMemoryVersion>
 */
class AutomationMemoryVersionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $content = fake()->paragraph();

        return [
            'automation_id' => Automation::factory(),
            'repository' => 'acme/widgets',
            'number' => 1,
            'content' => $content,
            'sha256' => hash('sha256', $content),
        ];
    }

    public function content(string $content): static
    {
        return $this->state(fn (): array => ['content' => $content, 'sha256' => hash('sha256', $content)]);
    }
}
