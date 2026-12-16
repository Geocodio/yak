<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;

/**
 * Which merge methods a repository allows and whether GitHub deletes the branch after a merge, cached per
 * repository. A request reads the cache and queues the refresh; a job uses {@see self::forJob()}.
 *
 * @phpstan-type Settings array{squash: bool, merge: bool, rebase: bool, deletesBranchOnMerge: bool}
 */
final class RepositoryMergeSettings
{
    public const FRESH_SECONDS = 600;

    public const METHODS = ['squash', 'merge', 'rebase'];

    /**
     * What a page shows: the cached settings, or null while they load.
     *
     * @return Settings|null
     */
    public static function forPage(string $repoSlug, Thread $thread): ?array
    {
        $fetched = RemoteRead::read(self::key($repoSlug), self::FRESH_SECONDS, static fn (): array => app(self::class)->fetch($repoSlug), RemoteAudience::forThread($thread));

        /** @var Settings|null */
        return is_array($fetched['data']) ? $fetched['data'] : null;
    }

    /**
     * For a queued job: the cache, or GitHub's answer stored for the next read. Null when GitHub cannot say.
     *
     * @return Settings|null
     */
    public function forJob(string $repoSlug): ?array
    {
        $cached = RemoteRead::peek(self::key($repoSlug), self::FRESH_SECONDS);

        if ($cached !== null && is_array($cached['data'])) {
            /** @var Settings */
            return $cached['data'];
        }

        try {
            $settings = $this->fetch($repoSlug);
        } catch (\Throwable) {
            return null;
        }

        RemoteRead::put(self::key($repoSlug), $settings);

        return $settings;
    }

    /**
     * The method to preselect: the person's last one when the repository still allows it, else the first allowed one
     * in GitHub's order (squash, merge, rebase). Null when no method is allowed or the settings are unknown.
     *
     * @param  Settings|null  $settings
     */
    public static function defaultMethod(?array $settings, ?User $user): ?string
    {
        if ($settings === null) {
            return null;
        }

        $last = $user?->last_merge_method;

        if ($last !== null && ($settings[$last] ?? false) === true) {
            return $last;
        }

        return array_find(self::METHODS, fn (string $method): bool => $settings[$method]);
    }

    /**
     * @return Settings
     */
    public function fetch(string $repoSlug): array
    {
        $response = app(AppService::class)->installationClient((int) config('yak.channels.github.installation_id'))
            ->get('https://api.github.com/repos/' . Repository::githubNameFor($repoSlug))
            ->throw();

        return [
            'squash' => (bool) $response->json('allow_squash_merge', true),
            'merge' => (bool) $response->json('allow_merge_commit', true),
            'rebase' => (bool) $response->json('allow_rebase_merge', true),
            'deletesBranchOnMerge' => (bool) $response->json('delete_branch_on_merge', false),
        ];
    }

    private static function key(string $repoSlug): string
    {
        return "merge-settings:{$repoSlug}";
    }
}
