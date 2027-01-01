<?php

namespace Database\Factories;

use App\Enums\SandboxServerState;
use App\Models\SandboxServer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SandboxServer>
 */
class SandboxServerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'runner-' . fake()->unique()->numberBetween(1, 9999),
            'state' => SandboxServerState::Active,
            'awake_cap' => null,
            'review_cap' => null,
            'accepts_threads' => false,
            'accepts_reviews' => true,
            'unreachable_since' => null,
        ];
    }

    public function draining(): static
    {
        return $this->state(fn (): array => ['state' => SandboxServerState::Draining, 'draining_since' => now()]);
    }
}
