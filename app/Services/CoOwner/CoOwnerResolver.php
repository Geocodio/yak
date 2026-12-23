<?php

namespace App\Services\CoOwner;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryPermission;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Collection;

/**
 * Chooses the people Yak asks to co-own a held change: the co-owner tagged
 * when the task was created, whoever requested
 * changes last, then the repository's fallback owner, and when none of them
 * can be asked, people who administer the repository on GitHub. Only linked users with write access count, the
 * requester is never asked, and at most three people are.
 *
 * @phpstan-type Outcome 'asked'|'not_linked'|'no_write_access'|'error'
 * @phpstan-type Kind 'tagged'|'changes_requester'|'fallback'|'repository_admin'
 */
class CoOwnerResolver
{
    public const MAX_ASKED = 3;

    public function __construct(
        private GitHubWriteAccess $writeAccess,
        private TaskRequester $requesters,
    ) {}

    /**
     * @return array{users: list<User>, attempts: list<array{entry: string, kind: string, outcome: string}>}
     */
    public function resolve(Repository $repository, YakTask $task): array
    {
        $requester = $this->requesters->for($task);
        /** @var list<User> $users */
        $users = [];
        $attempts = [];

        $skipIds = function () use (&$users, $requester): array {
            $ids = [];
            foreach ($users as $user) {
                $ids[] = $user->id;
            }
            if ($requester !== null) {
                $ids[] = $requester->id;
            }

            return $ids;
        };

        $record = function (string $entry, string $kind, array $resolved) use (&$users, &$attempts): void {
            if ($resolved['outcome'] !== 'asked') {
                $attempts[] = ['entry' => $entry, 'kind' => $kind, 'outcome' => $resolved['outcome']];

                return;
            }

            foreach ($resolved['users'] as $user) {
                $users[] = $user;
                $attempts[] = ['entry' => $entry, 'kind' => $kind, 'outcome' => 'asked'];
            }
        };

        $tagged = $task->rootTask()->taggedCoOwner;
        if ($tagged !== null) {
            $record($tagged->name, 'tagged', $this->classify($repository, 'tagged', [$tagged], $skipIds(), self::MAX_ASKED - count($users)));
        }

        $changesRequester = $this->changesRequester($task);
        if ($changesRequester !== null) {
            $record($changesRequester->name, 'changes_requester', $this->classify($repository, 'changes_requester', [$changesRequester], $skipIds(), self::MAX_ASKED - count($users)));
        }

        $fallback = $repository->defaultResponsibleUser;
        if ($fallback !== null && count($users) < self::MAX_ASKED) {
            $record($fallback->name, 'fallback', $this->classify($repository, 'fallback', [$fallback], $skipIds(), self::MAX_ASKED - count($users)));
        }

        if ($users === []) {
            foreach ($this->administratorsOf($repository, $skipIds()) as $administrator) {
                $record($administrator->name, 'repository_admin', $this->classify($repository, 'repository_admin', [$administrator], $skipIds(), self::MAX_ASKED - count($users)));
            }
        }

        return ['users' => $users, 'attempts' => $attempts];
    }

    /**
     * @param  list<int>  $skipUserIds
     * @return Collection<int, User>
     */
    private function administratorsOf(Repository $repository, array $skipUserIds): Collection
    {
        return User::query()
            ->whereIn('github_id', $repository->people()->where('permission', RepositoryPermission::Admin)->select('github_id'))
            ->whereNotIn('id', $skipUserIds)
            ->orderBy('id')
            ->limit(self::MAX_ASKED)
            ->get();
    }

    /**
     * @param  list<User>  $candidates
     * @param  list<int>  $skipUserIds
     * @return array{users: list<User>, kind: string, outcome: string}
     */
    private function classify(Repository $repository, string $kind, array $candidates, array $skipUserIds, ?int $limit): array
    {
        if ($candidates === []) {
            return ['users' => [], 'kind' => $kind, 'outcome' => 'not_linked'];
        }

        $candidates = array_values(array_filter($candidates, fn (User $user): bool => ! in_array($user->id, $skipUserIds, true)));
        if ($candidates === [] || ($limit !== null && $limit <= 0)) {
            return ['users' => [], 'kind' => $kind, 'outcome' => 'asked'];
        }

        $users = [];
        $outcomes = [];
        foreach ($candidates as $candidate) {
            if ($limit !== null && count($users) >= $limit) {
                break;
            }
            $outcome = $this->outcomeFor($repository, $candidate);
            $outcomes[] = $outcome;
            if ($outcome === 'asked') {
                $users[] = $candidate;
            }
        }

        $outcome = match (true) {
            $users !== [] => 'asked',
            in_array('error', $outcomes, true) => 'error',
            in_array('no_write_access', $outcomes, true) => 'no_write_access',
            default => 'not_linked',
        };

        return ['users' => $users, 'kind' => $kind, 'outcome' => $outcome];
    }

    private function outcomeFor(Repository $repository, User $user): string
    {
        return match ($this->writeAccess->check($repository, $user)) {
            'write' => 'asked',
            'read' => 'no_write_access',
            'unlinked' => 'not_linked',
            default => 'error',
        };
    }

    /** The user who most recently requested changes on any task of the conversation. */
    private function changesRequester(YakTask $task): ?User
    {
        $request = CoOwnerRequest::query()
            ->whereIn('task_id', $task->conversation()->pluck('id'))
            ->where('status', CoOwnerRequestStatus::ChangesRequested)
            ->whereNotNull('decided_by_user_id')
            ->latest('decided_at')
            ->latest('id')
            ->first();

        return $request?->decidedBy;
    }
}
