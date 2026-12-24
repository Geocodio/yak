<?php

namespace Database\Factories;

use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Models\Device;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Thread>
 */
class ThreadFactory extends Factory
{
    protected $model = Thread::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'public_id' => PublicId::generate(),
            'name' => fake()->unique()->slug(3),
            'title' => fake()->sentence(4),
            'repo' => 'acme/widgets',
            'status' => ThreadStatus::Open,
            'visibility' => ThreadVisibility::Team,
            'kind' => ThreadKind::General,
            'model' => 'sonnet',
            // A thread made here already has the settings baseline its first turn fetches from GitHub.
            'settings_baseline' => ['project' => 'absent'],
            'settings_baseline_commit' => str_repeat('0', 40),
            'settings_baseline_skills' => [],
            // A runner that a test gives the thread holds steps, as every runner that Yak starts now does.
            'runner_holds_generation' => fn (array $attributes): int => $attributes['runner_generation'] ?? 0,
        ];
    }

    /**
     * A private thread always has an owner.
     */
    public function private(?User $owner = null): static
    {
        return $this->state(fn (): array => [
            'visibility' => ThreadVisibility::Private,
            'owner_user_id' => $owner->id ?? User::factory()->create()->id,
        ]);
    }

    /**
     * An idea as the start form makes it: private, and in the empty workspace.
     */
    public function idea(?User $owner = null): static
    {
        return $this->private($owner)->state(fn (array $attributes): array => ['is_idea' => true, 'repo' => Repository::WORKSPACE_SLUG, 'created_by_user_id' => $attributes['owner_user_id']]);
    }

    /**
     * An idea that rests, without a day or until the start of `$day` in `$timezone`.
     */
    public function resting(?User $by = null, ?string $day = null, string $timezone = 'UTC'): static
    {
        return $this->state(fn (array $attributes): array => [
            'idea_rested_at' => now(),
            'idea_rested_by_user_id' => $by->id ?? $attributes['owner_user_id'] ?? null,
            'idea_rests_until' => $day,
            'idea_wakes_at' => $day === null ? null : CarbonImmutable::parse($day, $timezone)->utc(),
        ]);
    }

    public function letGo(): static
    {
        return $this->state(['idea_let_go_at' => now()]);
    }

    public function closed(): static
    {
        return $this->state([
            'status' => ThreadStatus::Closed,
            'closed_at' => now(),
            'close_reason' => 'merged',
        ]);
    }

    /**
     * A sub-thread of `$parent` (a new root thread when omitted). It copies
     * the root's visibility and owner, as the spawn code does. Its title is too
     * long for a short name, so pages call it by the `name` that a test gives.
     */
    public function child(?Thread $parent = null): static
    {
        return $this->state(function () use ($parent): array {
            $parent ??= Thread::factory()->create();
            $root = $parent->rootThread();

            return [
                'title' => 'A longer title about ' . fake()->sentence(4),
                'repo' => $parent->repo,
                'kind' => ThreadKind::Implement,
                'parent_thread_id' => $parent->id,
                'root_thread_id' => $root->id,
                'visibility' => $root->visibility,
                'owner_user_id' => $root->owner_user_id,
            ];
        });
    }

    public function ownedByDevice(?int $deviceId = null): static
    {
        return $this->state(fn (): array => [
            'owner_side' => ThreadOwnerSide::Device,
            'owner_device_id' => $deviceId ?? Device::factory(),
        ]);
    }

    public function paused(): static
    {
        return $this->state(fn (): array => [
            'sandbox_container' => 'yak-thread-' . fake()->unique()->numberBetween(1, 99999),
            'sandbox_state' => ThreadSandboxState::Paused,
            'sandbox_state_changed_at' => now(),
            'runner_state' => RunnerState::Idle,
            'runner_generation' => 1,
        ]);
    }

    public function stopped(): static
    {
        return $this->state(fn (): array => [
            'sandbox_container' => 'yak-thread-' . fake()->unique()->numberBetween(1, 99999),
            'sandbox_state' => ThreadSandboxState::Stopped,
            'sandbox_state_changed_at' => now(),
            'runner_state' => RunnerState::None,
        ]);
    }

    public function destroyed(): static
    {
        return $this->state([
            'sandbox_container' => null,
            'sandbox_state' => ThreadSandboxState::Destroyed,
            'sandbox_state_changed_at' => now(),
            'runner_state' => RunnerState::None,
        ]);
    }
}
