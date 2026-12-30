<?php

namespace Database\Factories;

use App\Enums\DeploymentStatus;
use App\Models\ReviewCopy;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class ReviewCopyFactory extends BranchDeploymentFactory
{
    protected $model = ReviewCopy::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            ...Arr::except(parent::definition(), 'branch_name'),
            'last_accessed_at' => now(),
            'hostname' => 't-' . Str::lower(Str::random(10)) . '.yak.example.com',
            'pr_number' => 7,
            'review_user_id' => User::factory(),
            'review_side' => 'head',
            // Last: it is made of the other values.
            'branch_name' => fn (array $attributes): string => "review:{$attributes['pr_number']}:{$attributes['review_user_id']}:{$attributes['review_side']}",
        ];
    }

    public function running(): static
    {
        return $this->state(fn (): array => ['status' => DeploymentStatus::Running, 'current_commit_sha' => str_repeat('a', 40), 'review_state' => ['latest_sha' => str_repeat('a', 40), 'base_sha' => str_repeat('b', 40)]]);
    }
}
