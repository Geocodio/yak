<?php

namespace App\Services\CoOwner;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a Yak user can write to a repository on GitHub. Checked by GitHub
 * user id, so a renamed login still resolves. Every failure is `error`, which
 * callers treat as no access.
 */
class GitHubWriteAccess
{
    public const ACCESS_CHECK_FAILED_REASON = 'Yak could not check your access on GitHub. Try again in a minute.';

    private const FRESH_SECONDS = 600;

    private const WRITE_ROLES = ['admin', 'maintain', 'write'];

    public function __construct(private AppService $github) {}

    /** One of 'write', 'read', 'unlinked' or 'error'. */
    public function check(Repository $repository, User $user, bool $isTimeBounded = false): string
    {
        if (! $user->hasLinkedGitHub()) {
            return 'unlinked';
        }

        $key = $this->cacheKey($repository, $user);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }

        try {
            $result = $this->lookup($repository, $user, $isTimeBounded);
        } catch (\Throwable $exception) {
            report($exception);
            Cache::put($key, 'error', now()->addMinute());

            return 'error';
        }

        Cache::put($key, $result, now()->addMinutes(10));

        return $result;
    }

    /**
     * Asks GitHub, uncached: 'write' or 'read'. Throws when GitHub cannot be reached.
     */
    private function lookup(Repository $repository, User $user, bool $isTimeBounded = false): string
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $login = $this->github->loginForUserId($installationId, (int) $user->github_id, $isTimeBounded);

        if ($login === null) {
            return 'read';
        }

        if ($login !== $user->github_login) {
            $user->update(['github_login' => $login]);
        }

        return self::grantsWrite($this->github->collaboratorPermission($installationId, $repository->github_full_name, $login, $isTimeBounded)) ? 'write' : 'read';
    }

    /**
     * The viewer's access for a page, without waiting on GitHub: one of 'write', 'read', 'unlinked', 'error', or
     * 'checking' while the first answer is on its way. The answer is cached per person and repository for ten minutes.
     *
     * @return 'write'|'read'|'unlinked'|'error'|'checking'
     */
    public function forPage(Repository $repository, User $user, RemoteAudience $audience): string
    {
        if (! $user->hasLinkedGitHub()) {
            return 'unlinked';
        }

        $repositoryId = $repository->id;
        $userId = $user->id;
        $fetched = RemoteRead::read(
            $this->readKey($repository, $user),
            self::FRESH_SECONDS,
            static function () use ($repositoryId, $userId): string {
                try {
                    return app(self::class)->lookup(Repository::query()->findOrFail($repositoryId), User::query()->findOrFail($userId));
                } catch (\Throwable $unreadable) {
                    report($unreadable);

                    throw new \RuntimeException('GitHub did not answer.');
                }
            },
            $audience,
        );

        if ($fetched['state'] === 'loading') {
            return 'checking';
        }

        return match ($fetched['data']) {
            'write', 'read', 'unlinked' => $fetched['state'] === 'unreachable' ? 'error' : $fetched['data'],
            default => 'error',
        };
    }

    public function hasWriteAccess(Repository $repository, User $user): bool
    {
        return $this->check($repository, $user) === 'write';
    }

    public function forget(Repository $repository, User $user): void
    {
        Cache::forget($this->cacheKey($repository, $user));
        RemoteRead::forget($this->readKey($repository, $user));
    }

    /** @param array<string, mixed>|null $permission */
    public static function grantsWrite(?array $permission): bool
    {
        if ($permission === null) {
            return false;
        }

        return in_array($permission['role_name'] ?? null, self::WRITE_ROLES, true)
            || data_get($permission, 'user.permissions.push') === true;
    }

    private function readKey(Repository $repository, User $user): string
    {
        return "co-owner-write-access:{$repository->id}:{$user->github_id}";
    }

    private function cacheKey(Repository $repository, User $user): string
    {
        return "co-owner:write-access:{$repository->id}:{$user->github_id}";
    }
}
