<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Cache;

/**
 * The repositories the GitHub App installation can see, and which of them are not on Yak yet.
 *
 * @phpstan-type AddableRepository array{id: ?int, fullName: string, name: string, description: ?string, defaultBranch: string, cloneUrl: string, private: bool, language: ?string, pushedAt: ?string, archived: bool}
 */
class InstallationRepositories
{
    /**
     * What the add page lists. The installation's repositories are a background read, so this answers at once:
     * `state` is `loading` until the first read lands, and the page reloads `catalog` when the read finishes.
     *
     * @return array{state: 'loading'|'ready'|'refreshing'|'unreachable', repositories: array<int, AddableRepository>, error: ?string, onYakCount: int}
     */
    public function catalog(?User $user): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if (! $installationId) {
            return ['state' => 'unreachable', 'repositories' => [], 'error' => 'The GitHub App is not connected yet. Check the GitHub check on the health page.', 'onYakCount' => 0];
        }

        $fetched = RemoteRead::read(
            "github-installation-repos:{$installationId}",
            300,
            static fn (): array => app(GitHubAppService::class)->listInstallationRepositories($installationId),
            RemoteAudience::forUser($user ?? 0, ['catalog']),
        );

        return [
            'state' => $fetched['state'],
            'repositories' => $this->addable($fetched['data'] ?? []),
            'error' => $fetched['state'] === 'unreachable' && $fetched['data'] === null ? 'Could not reach GitHub. Check the GitHub check on the health page, then try again.' : null,
            'onYakCount' => $this->onYakCount(),
        ];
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
