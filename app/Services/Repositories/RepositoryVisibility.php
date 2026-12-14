<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Events\RepositoryBecamePublic;
use App\Models\Repository;
use Throwable;

/**
 * Keeps `repositories.github_visibility` in step with GitHub. It never throws: when GitHub does not
 * answer or the answer is unclear, the known value stays and the caller gets null.
 */
class RepositoryVisibility
{
    private const GITHUB_URL = '#^(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)([^/]+/[^/]+?)(?:\.git)?/?$#i';

    public function __construct(private readonly AppService $github) {}

    /**
     * Ask GitHub and store the answer. Returns the stored value, or null when it could not be learned.
     * `$previous` is the value the repository had before it was reset, for the event.
     */
    public function refresh(Repository $repository, ?GitHubVisibility $previous = null): ?GitHubVisibility
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $fullName = (string) $repository->github_full_name;

        if ($installationId === 0 || ! str_contains($fullName, '/') || ! $this->cloneUrlMatches($repository, $fullName)) {
            return null;
        }

        try {
            $answer = $this->github->getRepositoryVisibility($installationId, $fullName);
        } catch (Throwable) {
            return null;
        }

        $visibility = $answer === null ? null : GitHubVisibility::tryFrom($answer);

        if ($visibility === null) {
            return null;
        }

        $this->store($repository, $visibility, $previous);

        return $visibility;
    }

    /**
     * Store public, for a signed event that says so while GitHub does not answer.
     */
    public function markPublic(Repository $repository, ?GitHubVisibility $previous = null): void
    {
        $this->store($repository, GitHubVisibility::Public, $previous);
    }

    public function ensureKnown(Repository $repository, ?GitHubVisibility $previous = null): void
    {
        if ($repository->github_visibility === null) {
            $this->refresh($repository, $previous);
        }
    }

    /**
     * Writes only when the row still holds the value read a moment ago, so of two refreshes that run
     * together one changes the row and sends the event.
     */
    private function store(Repository $repository, GitHubVisibility $visibility, ?GitHubVisibility $previous): void
    {
        $old = Repository::query()->whereKey($repository->getKey())->value('github_visibility');

        if ($old === $visibility) {
            $repository->setAttribute('github_visibility', $visibility)->syncOriginal();

            return;
        }

        $changed = Repository::query()->whereKey($repository->getKey())
            ->when($old === null, fn ($query) => $query->whereNull('github_visibility'), fn ($query) => $query->where('github_visibility', $old->value))
            ->update(['github_visibility' => $visibility->value]);

        $repository->setAttribute('github_visibility', $visibility)->syncOriginal();

        $wasClosed = in_array($previous ?? $old, [GitHubVisibility::Private, GitHubVisibility::Internal], true);

        if ($changed === 1 && $visibility === GitHubVisibility::Public && $wasClosed) {
            RepositoryBecamePublic::dispatch($repository);
        }
    }

    /**
     * A clone URL that names another repository than the one checked would make the answer about the wrong repo.
     */
    private function cloneUrlMatches(Repository $repository, string $fullName): bool
    {
        $gitUrl = trim((string) $repository->git_url);

        if ($gitUrl === '') {
            return true;
        }

        return preg_match(self::GITHUB_URL, $gitUrl, $match) === 1 && strcasecmp($match[1], $fullName) === 0;
    }
}
