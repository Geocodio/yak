<?php

namespace App\Channels\GitHub;

use App\Enums\RepositoryEntry;
use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a person on GitHub may start or steer Yak: their numeric GitHub id
 * belongs to a linked Yak user who can open the repository, or they have write
 * access to the repository. Bots never may. A failed lookup is a no, and is never cached.
 */
class AllowedPeople
{
    public function __construct(private readonly AppService $github) {}

    /**
     * The answer that needs no GitHub call: a Bot or an unusable payload is a no, a linked Yak user or a cached verdict
     * is what it was, and null means nobody asked yet.
     *
     * @param  array<string, mixed>  $user  the webhook payload `user` object, with the numeric `id`
     */
    public function knownToPermit(string $repoFullName, array $user): ?bool
    {
        $login = (string) ($user['login'] ?? '');
        $userId = (int) ($user['id'] ?? 0);

        if (($user['type'] ?? null) === 'Bot' || $login === '' || $userId <= 0) {
            return false;
        }

        if ($this->linkedUserCanOpen($repoFullName, $userId)) {
            return true;
        }

        $cached = Cache::get("allowed-people:{$repoFullName}:{$userId}");

        return is_bool($cached) ? $cached : null;
    }

    /** @param array<string, mixed> $user the webhook payload `user` object, with the numeric `id` */
    public function permits(string $repoFullName, array $user): bool
    {
        $known = $this->knownToPermit($repoFullName, $user);

        if ($known !== null) {
            return $known;
        }

        $login = (string) $user['login'];
        $userId = (int) $user['id'];
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId <= 0) {
            return false;
        }

        try {
            $permission = $this->github->collaboratorPermission($installationId, $repoFullName, $login, isTimeBounded: true);
            $permissionUserId = (int) data_get($permission, 'user.id', 0);
            $verdict = GitHubWriteAccess::grantsWrite($permission) && ($permissionUserId === 0 || $permissionUserId === $userId);
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }

        Cache::put("allowed-people:{$repoFullName}:{$userId}", $verdict, now()->addMinutes(5));

        return $verdict;
    }

    /** A linked Yak user is let in only for the repositories that Yak shows them. */
    private function linkedUserCanOpen(string $repoFullName, int $githubId): bool
    {
        $user = User::query()->where('github_id', $githubId)->first();

        return $user !== null && app(RepositoryPeople::class)->entry($user, Repository::resolveFromGitHub(null, $repoFullName)->slug ?? $repoFullName) === RepositoryEntry::Open;
    }
}
