<?php

namespace Database\Factories;

use App\Enums\MacRunState;
use App\Models\BuildMac;
use App\Models\MacRun;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MacRun>
 */
class MacRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'family_thread_id' => fn (array $attributes): int => $attributes['thread_id'] ?? fake()->unique()->numberBetween(100000, 999999),
            'command' => 'xcodebuild test',
            'paths' => ['.'],
            'minutes' => 60,
            'state' => MacRunState::Waiting,
            'files_bytes' => 5,
            'files_sha256' => hash('sha256', 'files'),
        ];
    }

    public function on(BuildMac $mac, MacRunState $state = MacRunState::Running): static
    {
        return $this->state(fn (): array => [
            'build_mac_id' => $mac->id,
            'state' => $state,
            'claimed_at' => now(),
            'started_at' => $state === MacRunState::Running ? now() : null,
        ]);
    }

    public function finished(): static
    {
        return $this->state(fn (): array => ['state' => MacRunState::Passed, 'exit_code' => 0, 'finished_at' => now()]);
    }
}
