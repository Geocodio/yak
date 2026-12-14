<?php

namespace Database\Factories;

use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Models\PublicTextCheck;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PublicTextCheck>
 */
class PublicTextCheckFactory extends Factory
{
    protected $model = PublicTextCheck::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'root_thread_id' => Thread::factory(),
            'from_thread_id' => fn (array $attributes): int => $attributes['root_thread_id'],
            'to_thread_id' => fn (array $attributes): int => Thread::factory()->child(Thread::withoutGlobalScopes()->whereKey($attributes['root_thread_id'])->firstOrFail())->create()->id,
            'kind' => PublicTextCheckKind::Message,
            'text' => fake()->sentence(),
            'state' => PublicTextCheckState::Waiting,
        ];
    }
}
