<?php

namespace Database\Factories;

use App\Enums\SandboxWarmupState;
use App\Models\Repository;
use App\Models\SandboxWarmup;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SandboxWarmup>
 */
class SandboxWarmupFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'repository_id' => Repository::factory(),
            'container' => 'yak-warm-' . Str::lower(Str::random(12)),
            'state' => SandboxWarmupState::Ready,
            'template_source' => null,
            'is_limited' => false,
            'holders' => ['tab-1' => now()->addMinute()->getTimestamp()],
            'lease_expires_at' => now()->addMinute(),
            'thread_id' => null,
        ];
    }

    public function starting(): static
    {
        return $this->state(['state' => SandboxWarmupState::Starting]);
    }

    public function expired(): static
    {
        return $this->state(['holders' => ['tab-1' => now()->subSecond()->getTimestamp()], 'lease_expires_at' => now()->subSecond()]);
    }
}
