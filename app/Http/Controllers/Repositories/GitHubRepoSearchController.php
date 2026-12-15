<?php

namespace App\Http\Controllers\Repositories;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class GitHubRepoSearchController extends Controller
{
    private const FRESH_SECONDS = 300;

    public function __invoke(Request $request): JsonResponse
    {
        $query = $request->string('q')->toString();
        $installationId = (int) config('yak.channels.github.installation_id');

        if (! $installationId) {
            return response()->json([
                'repos' => [],
                'error' => 'The GitHub App is not connected yet. Check the GitHub check on the health page.',
                'state' => 'unreachable',
                'data' => null,
                'updatedAt' => null,
            ]);
        }

        // The installation's repositories are read by a queued job; the answer is whatever was read last.
        $fetched = RemoteRead::read(
            "github-installation-repos:{$installationId}",
            self::FRESH_SECONDS,
            static fn (): array => app(GitHubAppService::class)->listInstallationRepositories($installationId),
            RemoteAudience::forUser($request->user() ?? abort(403), ['githubRepos']),
        );

        // `error` is what lets the picker distinguish "GitHub is unreachable"
        // from "nothing matched". Returning an empty list for both made an
        // outage look like the repository did not exist.
        $repos = $this->filteredRepos($fetched['data'] ?? [], $query);

        return response()->json([
            'repos' => $repos,
            'error' => $fetched['state'] === 'unreachable' && $fetched['data'] === null ? 'Could not reach GitHub. Check the GitHub check on the health page, then try again.' : null,
            'state' => $fetched['state'],
            'data' => $fetched['data'] === null ? null : $repos,
            'updatedAt' => $fetched['updatedAt'],
        ]);
    }

    /**
     * The installation's repository with this full name that Yak has not added yet, shaped like a search result.
     *
     * @return array{id: ?int, fullName: string, name: string, description: ?string, defaultBranch: string, cloneUrl: string, private: bool, language: ?string, pushedAt: ?string}|null
     */
    public function addable(string $fullName): ?array
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        try {
            $facts = $installationId === 0 ? null : app(GitHubAppService::class)->getRepository($installationId, $fullName, isTimeBounded: true);
        } catch (\Throwable) {
            $facts = null;
        }

        if ($facts === null || ! is_string($facts['full_name'] ?? null)) {
            return null;
        }

        $repos = [[
            'id' => $facts['id'], 'full_name' => $facts['full_name'], 'name' => $facts['name'] ?? Str::after($facts['full_name'], '/'),
            'description' => $facts['description'], 'default_branch' => $facts['default_branch'] ?? 'main',
            'clone_url' => $facts['clone_url'] ?? "https://github.com/{$facts['full_name']}.git",
            'private' => $facts['private'], 'language' => $facts['language'], 'pushed_at' => $facts['pushed_at'],
        ]];

        return $this->filteredRepos($repos, '')[0] ?? null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $repos
     * @return array<int, array{id: ?int, fullName: string, name: string, description: ?string, defaultBranch: string, cloneUrl: string, private: bool, language: ?string, pushedAt: ?string}>
     */
    private function filteredRepos(array $repos, string $query): array
    {
        // Match on both keys: a repository renamed on GitHub is still
        // tracked under its original slug, and must not look addable.
        $alreadyAdded = array_flip(array_map(strtolower(...), array_merge(
            Repository::pluck('slug')->all(),
            Repository::whereNotNull('github_full_name')->pluck('github_full_name')->all(),
        )));

        $available = array_filter(
            $repos,
            fn (array $repo): bool => ! isset($alreadyAdded[strtolower($repo['full_name'])]),
        );

        if ($query !== '') {
            $needle = strtolower($query);
            $available = array_filter(
                $available,
                fn (array $repo): bool => str_contains(strtolower($repo['name']), $needle)
                    || str_contains(strtolower($repo['full_name']), $needle),
            );
        }

        return array_map(fn (array $repo): array => [
            'id' => isset($repo['id']) ? (int) $repo['id'] : null,
            'fullName' => $repo['full_name'],
            'name' => $repo['name'],
            'description' => $repo['description'] ?? null,
            'defaultBranch' => $repo['default_branch'],
            'cloneUrl' => $repo['clone_url'],
            'private' => (bool) ($repo['private'] ?? false),
            'language' => $repo['language'] ?? null,
            'pushedAt' => $repo['pushed_at'] ?? null,
        ], array_slice(array_values($available), 0, 50));
    }
}
