<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\User;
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
