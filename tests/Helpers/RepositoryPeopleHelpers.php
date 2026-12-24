<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryPeople;

/** Yak follows GitHub again: nobody opens a repository that {@see letOpen()} did not let them open. */
function askGitHubWhoOpensRepositories(): RepositoryPeople
{
    app()->forgetInstance(RepositoryPeople::class);
    app()->scoped(RepositoryPeople::class, fn (): RepositoryPeople => new RepositoryPeople(app(AppService::class)));

    return app(RepositoryPeople::class);
}

/** Records that these people can open the repository on GitHub. Each of them gets a GitHub account when they have none. */
function letOpen(Repository $repository, RepositoryPermission $permission, User ...$people): void
{
    foreach ($people as $user) {
        if ($user->github_id === null) {
            $user->forceFill(['github_id' => 900_000 + $user->id, 'github_login' => "person-{$user->id}", 'github_linked_at' => now()])->save();
        }

        RepositoryPerson::query()->updateOrCreate(['repository_id' => $repository->id, 'github_id' => $user->github_id], ['permission' => $permission]);
    }

    $repository->update(['people_read_at' => now()]);
}

/**
 * What GitHub last answered about the repositories of this person, whom it links to GitHub: names, or the fields that
 * differ. They administer each one unless `permission` says otherwise.
 *
 * @param  string|array<string, mixed>  ...$repositories
 */
function offerRepositories(User $user, string|array ...$repositories): void
{
    config(['yak.channels.github.installation_id' => 42]);
    $user->forceFill(['github_id' => $user->github_id ?? 900_000 + $user->id, 'github_login' => $user->github_login ?? "person-{$user->id}", 'github_access_token' => 'gho_token'])->save();

    RemoteRead::put("github-person-accounts:42:{$user->id}:{$user->github_id}", ['readAt' => now()->toIso8601String(), 'accounts' => [], 'repositories' => array_map(function (string|array $repository): array {
        $fields = is_string($repository) ? ['full_name' => $repository] : $repository;

        return [
            'id' => 1000 + crc32($fields['full_name']) % 1000,
            'name' => explode('/', $fields['full_name'])[1],
            'description' => null,
            'default_branch' => 'main',
            'clone_url' => "https://github.com/{$fields['full_name']}.git",
            'pushed_at' => null,
            'private' => true,
            'language' => 'PHP',
            'archived' => false,
            'permission' => 'admin',
            ...$fields,
        ];
    }, $repositories)]);
}
