<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadLinearIssue>
 */
class ThreadLinearIssueFactory extends Factory
{
    protected $model = ThreadLinearIssue::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 9999);

        return [
            'thread_id' => Thread::factory(),
            'linear_issue_id' => fake()->uuid(),
            'identifier' => "ENG-{$number}",
            'title' => fake()->sentence(4),
            'url' => "https://linear.app/team/issue/ENG-{$number}",
            'state_name' => 'Todo',
            'state_type' => 'unstarted',
            'origin' => 'linked',
        ];
    }
}
