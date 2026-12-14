<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Events\RepositoryBecamePublic;
use App\Models\Repository;
use Throwable;

/**
 * Keeps `repositories.github_visibility` in step with GitHub. It never throws: when GitHub does not
 * answer, the known value stays and the caller gets null.
 */
class RepositoryVisibility
{
    public function __construct(private readonly AppService $github) {}

    /**
     * Ask GitHub and store the answer. Returns the stored value, or null when it could not be learned.
     */
    public function refresh(Repository $repository): ?GitHubVisibility
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $fullName = $repository->github_full_name;

        if ($installationId === 0 || ! str_contains($fullName, '/')) {
            return null;
        }

        try {
            $answer = $this->github->getRepositoryVisibility($installationId, $fullName);
        } catch (Throwable) {
            return null;
        }

        if ($answer === null) {
            return null;
        }

        $visibility = GitHubVisibility::tryFrom($answer) ?? GitHubVisibility::Private;
        $previous = $repository->github_visibility;

        if ($previous !== $visibility) {
            $repository->update(['github_visibility' => $visibility]);
        }

        if ($visibility === GitHubVisibility::Public && ($previous === GitHubVisibility::Private || $previous === GitHubVisibility::Internal)) {
            RepositoryBecamePublic::dispatch($repository);
        }

        return $visibility;
    }

    public function ensureKnown(Repository $repository): void
    {
        if ($repository->github_visibility === null) {
            $this->refresh($repository);
        }
    }
}
