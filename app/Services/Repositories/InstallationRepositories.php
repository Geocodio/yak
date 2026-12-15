<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The repositories the GitHub App installation can see, and which of them are not on Yak yet.
 *
 * @phpstan-type AddableRepository array{id: ?int, fullName: string, name: string, description: ?string, defaultBranch: string, cloneUrl: string, private: bool, language: ?string, pushedAt: ?string, archived: bool}
 */
class InstallationRepositories
{
    /**
     * The installation's repositories (cached), plus a human-readable reason when they could not be fetched.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: ?string}
     */
    public function fetch(): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if (! $installationId) {
            return [[], 'The GitHub App is not connected yet. Check the GitHub check on the health page.'];
        }

        try {
            $repos = Cache::remember(
                'github-installation-repos',
                300,
                fn (): array => app(GitHubAppService::class)->listInstallationRepositories($installationId),
            );

            return [$repos, null];
        } catch (\Throwable $e) {
            Log::warning('InstallationRepositories: could not list installation repositories', [
                'error' => $e->getMessage(),
            ]);

            return [[], 'Could not reach GitHub. Check the GitHub check on the health page, then try again.'];
        }
    }

    /**
     * The repositories that are not on Yak yet. Both the slug and the GitHub name are compared:
     * a repository renamed on GitHub is still tracked under its original slug and must not look addable.
     *
     * @param  array<int, array<string, mixed>>  $repos
     * @return array<int, AddableRepository>
     */
    public function addable(array $repos): array
    {
        $alreadyAdded = array_flip(array_merge(
            Repository::pluck('slug')->all(),
            Repository::whereNotNull('github_full_name')->pluck('github_full_name')->all(),
        ));

        return array_values(array_map(fn (array $repo): array => [
            'id' => isset($repo['id']) ? (int) $repo['id'] : null,
            'fullName' => $repo['full_name'],
            'name' => $repo['name'],
            'description' => $repo['description'] ?? null,
            'defaultBranch' => $repo['default_branch'],
            'cloneUrl' => $repo['clone_url'],
            'private' => (bool) ($repo['private'] ?? false),
            'language' => $repo['language'] ?? null,
            'pushedAt' => $repo['pushed_at'] ?? null,
            'archived' => (bool) ($repo['archived'] ?? false),
        ], array_filter($repos, fn (array $repo): bool => ! isset($alreadyAdded[$repo['full_name']]))));
    }

    public function onYakCount(): int
    {
        return Repository::whereNotNull('github_full_name')->count();
    }

    /**
     * Which CI system a repository uses ('none' when it cannot be told).
     */
    public function detectCiSystem(string $fullName): string
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($fullName === '' || ! $installationId) {
            return 'none';
        }

        try {
            return Cache::remember(
                "github-ci-detect:{$fullName}",
                300,
                fn (): string => app(GitHubAppService::class)->detectCiSystem($installationId, $fullName),
            );
        } catch (\Throwable) {
            return 'none';
        }
    }
}
