<?php

namespace App\Services\CoOwner;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;

/**
 * Whether a Yak user can write to a repository on GitHub. Checked by GitHub
 * user id, so a renamed login still resolves. Every failure is `error`, which
 * callers treat as no access: an unread or unreachable value never grants it.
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

        $key = self::readKey($repository, $user);
        $peeked = RemoteRead::peek($key, self::FRESH_SECONDS);

        if ($peeked !== null) {
            return $peeked['state'] === 'ready' && is_string($peeked['data']) ? $peeked['data'] : 'error';
        }

        try {
            $result = $this->lookup($repository, $user, $isTimeBounded);
        } catch (\Throwable $exception) {
            report($exception);
            RemoteRead::putFailure($key, 'GitHub did not answer.');

            return 'error';
        }

        RemoteRead::put($key, $result);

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
            self::readKey($repository, $user),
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

    /**
     * Whether the person is known to have write access, from the cache alone: never asks GitHub. An answer that is not
     * cached yet, or has gone stale, reads as no. Every decision that grants something reads this.
     */
    public static function isCachedWrite(Repository $repository, User $user): bool
    {
        $peeked = RemoteRead::peek(self::readKey($repository, $user), self::FRESH_SECONDS);

        return $peeked !== null && $peeked['state'] === 'ready' && $peeked['data'] === 'write';
    }

    /**
     * For display only (names, Needs you): also a `write` that went stale while its refresh is queued. Never decides
     * whether an action is allowed.
     */
    public static function isShownAsWriter(Repository $repository, User $user): bool
    {
        return self::isCachedWrite($repository, $user) || RemoteRead::whileRefreshing(self::readKey($repository, $user)) === 'write';
    }

    /**
     * The fresh cached answer, 'write' or 'read', or null when none is cached. Never asks GitHub.
     */
    public static function cachedAccess(Repository $repository, User $user): ?string
    {
        $peeked = RemoteRead::peek(self::readKey($repository, $user), self::FRESH_SECONDS);

        return $peeked !== null && $peeked['state'] === 'ready' && is_string($peeked['data']) ? $peeked['data'] : null;
    }

    /**
     * Whether the cache says nothing about a linked person: never read, or stale. A failed read is an answer.
     */
    public static function isUnread(Repository $repository, User $user): bool
    {
        return $user->hasLinkedGitHub() && RemoteRead::peek(self::readKey($repository, $user), self::FRESH_SECONDS) === null;
    }

    /**
     * Asks GitHub again unless the cached answer is younger than `$youngerThanSeconds`, for a job that keeps it fresh.
     */
    public function refresh(Repository $repository, User $user, int $youngerThanSeconds): void
    {
        $key = self::readKey($repository, $user);

        try {
            if ($user->hasLinkedGitHub() && RemoteRead::peek($key, $youngerThanSeconds) === null) {
                try {
                    RemoteRead::put($key, $this->lookup($repository, $user));
                } catch (\Throwable $exception) {
                    report($exception);
                    RemoteRead::putFailure($key, 'GitHub did not answer.');
                }
            }
        } finally {
            RemoteRead::clearMarkedRefresh($key);
        }
    }

    public function hasWriteAccess(Repository $repository, User $user): bool
    {
        return $this->check($repository, $user) === 'write';
    }

    public function forget(Repository $repository, User $user): void
    {
        RemoteRead::forget(self::readKey($repository, $user));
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

    /**
     * The one cache entry of a person's access to a repository, read by pages and by the checks that gate an action.
     */
    public static function readKey(Repository $repository, User $user): string
    {
        return "co-owner-write-access:{$repository->id}:{$user->github_id}";
    }
}
