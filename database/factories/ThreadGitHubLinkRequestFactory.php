<?php

namespace Database\Factories;

use App\Models\Thread;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThreadGitHubLinkRequest>
 */
class ThreadGitHubLinkRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'user_id' => User::factory(),
            'reason' => 're-run the failed lint job on #412',
            'state' => 'open',
        ];
    }
}
