<?php

namespace Tests\Support;

use App\Enums\RepositoryEntry;
use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everyone can open every repository, and only administrators of Yak manage one. Most tests are not about who may open a
 * repository on GitHub and bind this; {@see \askGitHubWhoOpensRepositories()} brings the real rule back.
 */
class OpenRepositoryPeople extends RepositoryPeople
{
    public function __construct() {}

    public function canSee(?User $user, Repository $repository): bool
    {
        return $user !== null;
    }

    public function canSeeSlug(?User $user, string $slug): bool
    {
        return $user !== null;
    }

    public function permission(User $user, Repository $repository): ?RepositoryPermission
    {
        return $user->isAdmin() ? RepositoryPermission::Admin : RepositoryPermission::Write;
    }

    public function canAdminister(?User $user, Repository $repository): bool
    {
        return $user !== null && $user->isAdmin();
    }

    public function entry(?User $user, string $slug): RepositoryEntry
    {
        return RepositoryEntry::Open;
    }

    public function newestRead(): ?CarbonImmutable
    {
        return null;
    }

    public function stateFor(User $user, ?CarbonImmutable $newestRead): string
    {
        return 'ready';
    }

    public function scopeRepositories(Builder $query, User $user): void {}

    public function scopeSlugColumn(Builder $query, string $column, User $user): void {}

    public function scopeThreadFamilies(Builder|\Illuminate\Database\Query\Builder $query, string $threads, User $user): void {}

    public function readFamilies(iterable $threads): void {}

    public function canSeeThread(User $user, Thread $thread): bool
    {
        return true;
    }

    public function scopePeopleOfThread(Builder $people, Thread $thread): void {}

    public function scopePeople(Builder $people, Repository $repository): void {}

    public function openToReadersOf(Thread $thread): array
    {
        return array_values(Repository::selectable()->pluck('slug')->map(strval(...))->all());
    }

    public function sync(Repository $repository): void {}
}
