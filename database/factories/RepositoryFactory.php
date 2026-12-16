<?php

namespace Database\Factories;

use App\Enums\GitHubVisibility;
use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Repository>
 */
class RepositoryFactory extends Factory
{
    protected $model = Repository::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = fake()->unique()->slug(2);

        return [
            'slug' => $slug,
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'is_default' => false,
            'is_active' => true,
            'setup_status' => 'ready',
            'sandbox_snapshot' => 'yak-tpl-' . $slug . '/ready',
            // Align with current config so existing tests don't accidentally
            // trip the drift check. Tests that want drift set this explicitly.
            'sandbox_base_version' => (int) config('yak.sandbox.base_version', 1),
            'path' => '/home/yak/repos/' . $slug,
            'git_url' => 'https://github.com/acme/' . $slug . '.git',
            'default_branch' => 'main',
            'ci_system' => 'github_actions',
            'github_visibility' => GitHubVisibility::Private,
        ];
    }

    public function public(): static
    {
        return $this->state(fn (): array => ['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);
    }

    public function unknownVisibility(): static
    {
        return $this->state(fn (): array => ['github_visibility' => null]);
    }

    public function pendingSetup(): static
    {
        return $this->state(fn (): array => [
            'setup_status' => 'pending',
            'sandbox_snapshot' => null,
            'sandbox_base_version' => null,
        ]);
    }

    public function workspace(): static
    {
        return $this->state(fn (): array => [
            'slug' => Repository::WORKSPACE_SLUG,
            'name' => 'Workspace',
            'is_workspace' => true,
            'path' => '/home/yak/workspace',
            'ci_system' => 'none',
        ]);
    }

    public function default(): static
    {
        return $this->state(fn (): array => [
            'is_default' => true,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => [
            'is_active' => false,
        ]);
    }

    public function withAuth(): static
    {
        return $this->state(fn (): array => [
            'setup_status' => 'ready',
            'notes' => 'Configured with deploy key authentication.',
        ]);
    }

    public function withSentry(): static
    {
        return $this->state(fn (): array => [
            'sentry_projects' => [fake()->slug(2)],
        ]);
    }
}
