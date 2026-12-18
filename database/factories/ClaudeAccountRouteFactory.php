<?php

namespace Database\Factories;

use App\Enums\ClaudeAccountWork;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClaudeAccountRoute>
 */
class ClaudeAccountRouteFactory extends Factory
{
    protected $model = ClaudeAccountRoute::class;

    public function definition(): array
    {
        return [
            'repo' => ClaudeAccountRoute::ALL_REPOSITORIES,
            'work' => ClaudeAccountWork::Reviews,
            'claude_account_id' => ClaudeAccount::factory()->system(),
        ];
    }
}
