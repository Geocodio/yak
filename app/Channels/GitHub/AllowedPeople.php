<?php

namespace App\Channels\GitHub;

use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a person on GitHub may start or steer Yak: their numeric GitHub id
 * belongs to a linked Yak user, or they have write access to the repository.
 * Bots never may. A failed lookup is a no, and is never cached.
 */
class AllowedPeople
{
    public function __construct(private readonly AppService $github) {}

    /** @param array<string, mixed> $user the webhook payload `user` object, with the numeric `id` */
    public function permits(string $repoFullName, array $user): bool
    {
        $login = (string) ($user['login'] ?? '');
        $userId = (int) ($user['id'] ?? 0);

        if (($user['type'] ?? null) === 'Bot' || $login === '' || $userId <= 0) {
            return false;
        }

        if (User::query()->where('github_id', $userId)->exists()) {
            return true;
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId <= 0) {
            return false;
        }

        $key = "allowed-people:{$repoFullName}:{$userId}";
        $cached = Cache::get($key);
        if (is_bool($cached)) {
            return $cached;
        }

        try {
            $permission = $this->github->collaboratorPermission($installationId, $repoFullName, $login, isTimeBounded: true);
            $permissionUserId = (int) data_get($permission, 'user.id', 0);
            $verdict = GitHubWriteAccess::grantsWrite($permission) && ($permissionUserId === 0 || $permissionUserId === $userId);
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }

        Cache::put($key, $verdict, now()->addMinutes(5));

        return $verdict;
    }
}
