<?php

namespace Database\Factories;

use App\Models\PullRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PullRequest>
 */
class PullRequestFactory extends Factory
{
    protected $model = PullRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repo' => 'acme/api',
            'number' => fake()->unique()->numberBetween(1, 99999),
            'title' => fake()->sentence(4),
            'url' => fn (array $attributes) => "https://github.com/{$attributes['repo']}/pull/{$attributes['number']}",
            'author_login' => 'noor',
            'state' => 'open',
            'is_draft' => false,
            'head_ref' => 'feature/' . fake()->slug(2),
            'head_sha' => fake()->sha1(),
            'base_ref' => 'main',
            'additions' => 20,
            'deletions' => 4,
            'changed_files' => 3,
            'commits' => 2,
            'requested_reviewers' => [],
            'assignees' => [],
            'reviews' => [],
            'linear_issues' => [],
            'opened_at' => now()->subDay(),
            'github_updated_at' => now()->subHour(),
        ];
    }

    public function draft(): self
    {
        return $this->state(['is_draft' => true]);
    }

    public function asking(string ...$logins): self
    {
        return $this->state(['requested_reviewers' => array_values($logins)]);
    }

    public function reviewedBy(string $login, string $state = 'approved', ?string $commitSha = null, ?int $commits = null): self
    {
        return $this->state(fn (array $attributes) => ['reviews' => [...$attributes['reviews'] ?? [], $login => [
            'state' => $state,
            'commitSha' => $commitSha ?? $attributes['head_sha'],
            'commits' => $commits,
            'dismissed' => false,
            'name' => $login,
        ]]]);
    }
}
