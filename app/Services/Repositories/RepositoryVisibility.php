<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Events\RepositoryBecamePublic;
use App\Events\RepositoryKnownNotPublic;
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
     */
    public function refresh(Repository $repository): ?GitHubVisibility
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $fullName = (string) $repository->github_full_name;

        if ($installationId === 0 || ! str_contains($fullName, '/') || ! $this->cloneUrlMatches($repository, $fullName)) {
            return null;
        }

        $stored = $this->storedValue($repository);

        try {
            $answer = $this->github->getRepositoryVisibility($installationId, $fullName);
        } catch (Throwable) {
            return null;
        }

        $visibility = $answer === null ? null : GitHubVisibility::tryFrom($answer);

        if ($visibility === null) {
            return null;
        }

        return $this->store($repository, $visibility, $stored);
    }

    /**
     * Store public, for a signed event that says so.
     */
    public function markPublic(Repository $repository): void
    {
        $this->store($repository, GitHubVisibility::Public, $this->storedValue($repository));
    }

    public function ensureKnown(Repository $repository): void
    {
        if ($repository->github_visibility === null) {
            $this->refresh($repository);
        }
    }

    private function storedValue(Repository $repository): ?GitHubVisibility
    {
        return Repository::query()->whereKey($repository->getKey())->value('github_visibility');
    }

    /**
     * Writes only while the row still holds `$expected`, so a late answer never overwrites a newer value
     * and of two refreshes that run together one changes the row and sends the event. Returns the value
     * the row holds afterwards.
     */
    private function store(Repository $repository, GitHubVisibility $visibility, ?GitHubVisibility $expected): GitHubVisibility
    {
        if ($expected === $visibility) {
            $repository->setAttribute('github_visibility', $visibility)->syncOriginal();

            return $visibility;
        }

        $changed = Repository::query()->whereKey($repository->getKey())
            ->when($expected === null, fn ($query) => $query->whereNull('github_visibility'), fn ($query) => $query->where('github_visibility', $expected?->value))
            ->update(['github_visibility' => $visibility->value]);

        if ($changed === 0) {
            $stored = $this->storedValue($repository);
            $repository->setAttribute('github_visibility', $stored)->syncOriginal();

            return $stored ?? $visibility;
        }

        $repository->setAttribute('github_visibility', $visibility)->syncOriginal();

        if ($visibility === GitHubVisibility::Public) {
            RepositoryBecamePublic::dispatch($repository);
        } elseif ($expected === null) {
            RepositoryKnownNotPublic::dispatch($repository);
        }

        return $visibility;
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
