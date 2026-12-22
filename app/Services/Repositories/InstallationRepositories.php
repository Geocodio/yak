<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\GitHub\GitHubAsPerson;
use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * The repositories the GitHub App installation can see, as one person sees them on GitHub, and which of them are not on
 * Yak yet.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 *
 * @phpstan-type AddableRepository array{id: ?int, fullName: string, name: string, description: ?string, defaultBranch: string, cloneUrl: string, private: bool, language: ?string, pushedAt: ?string, archived: bool}
 */
class InstallationRepositories
{
    /** How old GitHub's answer may be when it decides who may add a repository. */
    private const int TRUSTED_MINUTES = 15;

    /**
     * What the add page lists: the repositories that this person administers on GitHub, and for an administrator of Yak
     * every one they can open. GitHub is asked as the person in the background, so this answers at once: `state` is
     * `loading` until the first read lands, and the page reloads `catalog` when the read finishes. `connect` says that
     * Yak cannot ask in their name, because they never connected GitHub or have to do it again.
     *
     * @return array{state: 'loading'|'ready'|'refreshing'|'unreachable', repositories: array<int, AddableRepository>, error: ?string, onYakCount: int, connect: 'connect'|'reconnect'|null}
     */
    public function catalog(User $user): array
    {
        $empty = ['state' => 'ready', 'repositories' => [], 'error' => null, 'onYakCount' => 0, 'connect' => null];

        if ((int) config('yak.channels.github.installation_id') === 0) {
            return [...$empty, 'state' => 'unreachable', 'error' => 'The GitHub App is not connected yet. Check the GitHub check on the health page.'];
        }

        if ($user->github_access_token === null) {
            return [...$empty, 'connect' => $user->hasLinkedGitHub() ? 'reconnect' : 'connect'];
        }

        $fetched = $this->read($user);
        $theirs = self::manageableBy($user, $fetched['data'] ?? []);
        $addable = $this->addable($theirs);

        return [
            'state' => $fetched['state'],
            'repositories' => $addable,
            'error' => $fetched['state'] === 'unreachable' && $fetched['data'] === null ? 'GitHub did not answer. Try again in a moment.' : null,
            'onYakCount' => count($theirs) - count($addable),
            'connect' => null,
        ];
    }

    /**
     * The repository as GitHub last showed it to this person, when it is theirs to add; null otherwise. What the browser
     * sends is never enough to add a repository, and neither is an answer that GitHub gave long ago.
     *
     * @return array{id: int, full_name: string, permission: string}|null
     */
    public function offeredTo(User $user, string $fullName): ?array
    {
        if ($user->github_access_token === null || (int) config('yak.channels.github.installation_id') === 0) {
            return null;
        }

        $fetched = $this->read($user);

        if ($fetched['updatedAt'] === null || CarbonImmutable::parse($fetched['updatedAt'])->lt(now()->subMinutes(self::TRUSTED_MINUTES))) {
            return null;
        }

        $found = array_find(self::manageableBy($user, $fetched['data'] ?? []), fn (array $repository): bool => strcasecmp((string) $repository['full_name'], $fullName) === 0);

        return $found === null ? null : ['id' => (int) $found['id'], 'full_name' => (string) $found['full_name'], 'permission' => (string) $found['permission']];
    }

    /** Makes the next read ask GitHub again, for a person who just gave the app access to more repositories. */
    public function forget(User $user): void
    {
        RemoteRead::invalidate(self::readKey($user));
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
        $alreadyAdded = array_flip(array_map(mb_strtolower(...), array_merge(
            Repository::query()->withoutVisibilityScope()->pluck('slug')->all(),
            Repository::query()->withoutVisibilityScope()->whereNotNull('github_full_name')->pluck('github_full_name')->all(),
        )));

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
        ], array_filter($repos, fn (array $repo): bool => ! isset($alreadyAdded[mb_strtolower($repo['full_name'])]))));
    }

    /**
     * @return FetchedData
     */
    private function read(User $user): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $userId = $user->id;

        return RemoteRead::read(
            self::readKey($user),
            300,
            static fn (): array => app(GitHubAsPerson::class)->installationRepositories(User::query()->findOrFail($userId), $installationId),
            RemoteAudience::forUser($user, ['catalog', 'githubRepos']),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $repositories
     * @return list<array<string, mixed>>
     */
    private static function manageableBy(User $user, array $repositories): array
    {
        return array_values(array_filter($repositories, fn (array $repository): bool => $user->isAdmin() || ($repository['permission'] ?? null) === RepositoryPermission::Admin->value));
    }

    private static function readKey(User $user): string
    {
        return 'github-person-repositories:' . (int) config('yak.channels.github.installation_id') . ":{$user->id}:{$user->github_id}";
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
