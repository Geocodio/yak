<?php

namespace Database\Factories;

use App\Enums\StepHoldKind;
use App\Models\StepHold;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StepHold>
 */
class StepHoldFactory extends Factory
{
    protected $model = StepHold::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'runner_generation' => 1,
            'tool_use_id' => 'toolu_' . fake()->unique()->bothify('########'),
            'tool_name' => 'Bash',
            'tool_input' => ['command' => 'npm publish'],
            'kind' => StepHoldKind::Held,
            'title' => 'Publish the package',
        ];
    }
}
