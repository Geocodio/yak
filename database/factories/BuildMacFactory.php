<?php

namespace Database\Factories;

use App\Enums\BuildMacState;
use App\Models\BuildMac;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BuildMac>
 */
class BuildMacFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'mac-' . fake()->unique()->numberBetween(1, 9999),
            'token_hash' => BuildMac::hashToken(BuildMac::generateToken()),
            'state' => BuildMacState::Active,
            'slots' => 1,
            'free_disk_bytes' => 200 * 1024 ** 3,
            'last_reported_at' => now(),
        ];
    }

    public function paused(): static
    {
        return $this->state(['state' => BuildMacState::Paused]);
    }

    public function silent(): static
    {
        return $this->state(fn (): array => ['last_reported_at' => now()->subSeconds(BuildMac::SILENT_SECONDS + 1)]);
    }
}
