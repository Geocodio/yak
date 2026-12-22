<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryEntry;
use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\ThreadAccess;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The one place that decides who may use a repository in Yak: whoever can open it on GitHub, administrators of Yak
 * included. It answers from the `repository_people` table, which a job reads from GitHub every ten minutes, so a page
 * never waits for GitHub. A read that is older than a day opens nothing.
 *
 * It says who may see and use a repository. Whether a pull request needs a second person is a live question to GitHub,
 * and {@see GitHubWriteAccess} asks it.
 */
class RepositoryPeople
{
    /** How long the last read stays valid while GitHub does not answer. */
    public const int VALID_HOURS = 24;

    /** Pages say that the list may be out of date after this long, which is several missed reads. */
    public const int LATE_MINUTES = 60;

    private const int REMEMBER_SECONDS = 20;

    /** GitHub is asked about each member of the enterprise one by one, so an internal repository is read less often. */
    private const int INTERNAL_MINUTES = 60;

    /** Set while the last read of any repository failed, so a page can say that GitHub does not answer. */
    public const string FAILED_KEY = 'repository-people:failed';

    /** Values of a `repo` column that name no repository: files without git, and a request that did not pick one yet. */
    private const array NO_REPOSITORY = [Repository::WORKSPACE_SLUG, Thread::UNKNOWN_REPOSITORY, ''];

    /** @var array<string, array<string, RepositoryPermission>> the slugs a person can open, by user and GitHub id */
    private array $visible = [];

    /** @var list<string>|null */
    private ?array $known = null;

    private ?CarbonImmutable $rememberedSince = null;

    public function __construct(private readonly AppService $github) {}

    /** Drops what this request or job remembers, after a change to a repository or its people. */
    public function forget(): void
    {
        $this->visible = [];
        $this->known = null;
        $this->rememberedSince = null;
    }

    /** One page reads the table once, and a process that runs for days still hears of a change within seconds. */
    private function forgetWhenOld(): void
    {
        if ($this->rememberedSince === null || $this->rememberedSince->lt(now()->subSeconds(self::REMEMBER_SECONDS))) {
            $this->forget();
            $this->rememberedSince = CarbonImmutable::now();
        }
    }

    public function canSee(?User $user, Repository $repository): bool
    {
        return $user !== null && ($repository->is_workspace || $this->permission($user, $repository) !== null);
    }

    public function canSeeSlug(?User $user, string $slug): bool
    {
        return $user !== null && (in_array($slug, self::NO_REPOSITORY, true) || isset($this->permissions($user)[$slug]));
    }

    /** What the person may do there on GitHub, or null when they cannot open it. */
    public function permission(User $user, Repository $repository): ?RepositoryPermission
    {
        return $this->permissions($user)[$repository->slug] ?? null;
    }

    /**
     * Changing how Yak works with a repository: its administrators on GitHub, and Yak administrators who can open it.
     */
    public function canAdminister(?User $user, Repository $repository): bool
    {
        return $user !== null
            && $this->canSee($user, $repository)
            && ($user->isAdmin() || $this->permission($user, $repository) === RepositoryPermission::Admin);
    }

    /**
     * The answer for somebody who asks for work in a repository, with the reason when they may not. `$user` is null for a
     * sender whom Yak cannot match to a person.
     */
    public function entry(?User $user, string $slug): RepositoryEntry
    {
        if ($user === null) {
            return RepositoryEntry::NoAccount;
        }

        if ($this->canSeeSlug($user, $slug)) {
            return RepositoryEntry::Open;
        }

        if (! $user->hasLinkedGitHub()) {
            return RepositoryEntry::GitHubNotConnected;
        }

        $readAt = Repository::query()->withoutVisibilityScope()->where('slug', $slug)->first(['id', 'people_read_at']);

        return $readAt !== null && ! $this->isRead($readAt) ? RepositoryEntry::NotReadYet : RepositoryEntry::Closed;
    }

    /** When Yak last read from GitHub who can open a repository, of whichever repository that was. */
    public function newestRead(): ?CarbonImmutable
    {
        $newest = Repository::selectable()->withoutVisibilityScope()->toBase()->max('people_read_at');

        return $newest === null ? null : CarbonImmutable::parse($newest);
    }

    /**
     * Why a person sees the repositories they see:
     *
     * - `not_connected`: Yak does not know who this is on GitHub.
     * - `reading`: Yak has not read who can open the repositories yet.
     * - `unreachable`: the same, and GitHub did not answer the last time.
     * - `late`: the list is the last one Yak read, more than an hour ago.
     *
     * @return 'not_connected'|'reading'|'unreachable'|'late'|'ready'
     */
    public function stateFor(User $user, ?CarbonImmutable $newestRead): string
    {
        return match (true) {
            ! $user->hasLinkedGitHub() => 'not_connected',
            $newestRead === null && Repository::selectable()->withoutVisibilityScope()->doesntExist() => 'ready',
            $newestRead === null, $newestRead->lt(now()->subHours(self::VALID_HOURS)) => Cache::has(self::FAILED_KEY) ? 'unreachable' : 'reading',
            $newestRead->lt(now()->subMinutes(self::LATE_MINUTES)) => 'late',
            default => 'ready',
        };
    }

    /**
     * The first reason that keeps one of these people out of the repository. A request in a thread speaks for everyone
     * who asked there, so Yak brings in another repository only when all of them can open it.
     *
     * @param  iterable<User|null>  $people
     */
    public function entryForAll(iterable $people, string $slug): RepositoryEntry
    {
        foreach ($people as $person) {
            $entry = $this->entry($person, $slug);

            if ($entry !== RepositoryEntry::Open) {
                return $entry;
            }
        }

        return RepositoryEntry::Open;
    }

    /**
     * @param  Builder<covariant Repository>  $query
     */
    public function scopeRepositories(Builder $query, User $user): void
    {
        $query->where(fn (Builder $open) => $open
            ->where('repositories.is_workspace', true)
            ->orWhereIn('repositories.slug', array_map(strval(...), array_keys($this->permissions($user)))));
    }

    /**
     * Keeps the rows whose repository the person can open. A slug that Yak no longer has stays hidden.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    public function scopeSlugColumn(Builder $query, string $column, User $user): void
    {
        $query->where(fn (Builder $open) => $open->whereNull($column)->orWhereIn($column, $this->openSlugs($user)));
    }

    /**
     * Hides the thread families in which any thread uses a repository that the person cannot open. A repository that was
     * removed from Yak leaves its threads to their owner, because nobody else can be checked.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>|QueryBuilder  $query
     * @param  string  $threads  the name or alias of the `threads` table in the query
     */
    public function scopeThreadFamilies(Builder|QueryBuilder $query, string $threads, User $user): void
    {
        $open = $this->openSlugs($user);
        $known = [...$this->knownSlugs(), ...self::NO_REPOSITORY];

        $families = fn (string $column): QueryBuilder => DB::table('threads as repository_thread')
            ->select('repository_root.id')
            ->join('threads as repository_root', 'repository_root.id', '=', DB::raw('coalesce(repository_thread.root_thread_id, repository_thread.id)'))
            ->when($column === 'family_repository.repo', fn (QueryBuilder $extras) => $extras->join('thread_repositories as family_repository', 'family_repository.thread_id', '=', 'repository_thread.id'))
            ->whereNotIn($column, $open)
            ->where(fn (QueryBuilder $unowned) => $unowned
                ->whereIn($column, $known)
                ->orWhereNull('repository_root.owner_user_id')
                ->orWhere('repository_root.owner_user_id', '!=', $user->id));

        // MariaDB runs a UNION inside IN again for every row; from a derived table it runs once.
        $closedRoots = DB::query()->fromSub($families('repository_thread.repo')->union($families('family_repository.repo')), 'closed_roots')->select('id');

        $query
            ->whereNotIn("{$threads}.id", $closedRoots)
            ->where(fn (Builder|QueryBuilder $child) => $child->whereNull("{$threads}.root_thread_id")->orWhereNotIn("{$threads}.root_thread_id", $closedRoots));
    }

    /** The same rule as {@see scopeThreadFamilies()} for one thread. */
    public function canSeeThread(User $user, Thread $thread): bool
    {
        $slugs = $this->familySlugs($thread);
        $isOwner = $thread->effectiveOwnerUserId() === $user->id;

        return array_all($slugs, fn (string $slug): bool => $this->canSeeSlug($user, $slug)
            || ($isOwner && ! in_array($slug, $this->knownSlugs(), true)));
    }

    /**
     * The repositories that everyone who sees the thread can open: what Claude may read there without telling somebody more
     * than GitHub does.
     *
     * @return list<string>
     */
    public function openToReadersOf(Thread $thread): array
    {
        $readerIds = app(ThreadAccess::class)->peopleWhoCanSee($thread)->pluck('github_id')->all();

        if ($readerIds === []) {
            return [];
        }

        return array_values(Repository::selectable()->withoutVisibilityScope()
            ->where(fn (Builder $open) => $open
                ->where('github_visibility', GitHubVisibility::Public)
                ->orWhere(fn (Builder $private) => $private
                    ->where('people_read_at', '>=', now()->subHours(self::VALID_HOURS))
                    ->whereHas('people', fn (Builder $people) => $people->whereIn('github_id', $readerIds), '=', count($readerIds))))
            ->orderBy('slug')
            ->pluck('slug')->map(strval(...))->all());
    }

    /** Whether the first thread's family works in every repository of the second one's, so it learns of no other. */
    public function coversRepositories(Thread $thread, Thread $other): bool
    {
        return array_diff($this->familySlugs($other), $this->familySlugs($thread), self::NO_REPOSITORY) === [];
    }

    /**
     * Keeps the people who can open every repository of the thread's family.
     *
     * @param  Builder<User>  $people
     */
    public function scopePeopleOfThread(Builder $people, Thread $thread): void
    {
        $slugs = array_values(array_diff($this->familySlugs($thread), self::NO_REPOSITORY));
        $repositories = Repository::query()->withoutVisibilityScope()->whereIn('slug', $slugs)->get()->keyBy('slug');
        $ownerId = $thread->effectiveOwnerUserId();

        foreach ($slugs as $slug) {
            $repository = $repositories->get($slug);

            if ($repository === null) {
                $people->where('users.id', $ownerId ?? 0);

                continue;
            }

            $this->scopePeople($people, $repository);
        }
    }

    /**
     * Keeps the people who can open the repository.
     *
     * @param  Builder<User>  $people
     */
    public function scopePeople(Builder $people, Repository $repository): void
    {
        $people->whereNotNull('users.github_id');

        if ($repository->github_visibility === GitHubVisibility::Public) {
            return;
        }

        $people->whereExists(RepositoryPerson::query()
            ->selectRaw('1')
            ->join('repositories as people_repository', 'people_repository.id', '=', 'repository_people.repository_id')
            ->where('repository_people.repository_id', $repository->id)
            ->where('people_repository.people_read_at', '>=', now()->subHours(self::VALID_HOURS))
            ->whereColumn('repository_people.github_id', 'users.github_id')
            ->toBase());
    }

    /**
     * Reads from GitHub who can open the repository and stores it. Throws when GitHub does not answer, and the last read
     * then stays.
     */
    public function sync(Repository $repository): void
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId === 0 || $repository->is_workspace) {
            return;
        }

        $people = $this->github->repositoryCollaborators($installationId, $repository->github_full_name);

        // Someone always administers a repository, so an empty list is a wrong answer and must not close it for everyone.
        if ($people === []) {
            throw new RuntimeException("GitHub named nobody who can open {$repository->github_full_name}.");
        }

        if ($repository->github_visibility === GitHubVisibility::Internal) {
            $people += $this->rememberedMembers($repository, fn (): array => $this->membersOfInternal($installationId, $repository, User::query()->whereNotNull('github_id')->get()));
        }

        $before = $repository->people()->pluck('permission', 'github_id')->map(fn (RepositoryPermission $permission): string => $permission->value)->all();
        $after = array_map(fn (RepositoryPermission $permission): string => $permission->value, $people);

        DB::transaction(function () use ($repository, $after): void {
            $repository->people()->whereNotIn('github_id', array_keys($after))->delete();

            foreach (array_chunk($after, 500, true) as $chunk) {
                RepositoryPerson::query()->upsert(array_map(fn (int $githubId, string $permission): array => ['repository_id' => $repository->id, 'github_id' => $githubId, 'permission' => $permission], array_keys($chunk), array_values($chunk)), ['repository_id', 'github_id'], ['permission']);
            }

            Repository::query()->withoutVisibilityScope()->whereKey($repository->id)->toBase()->update(['people_read_at' => now()]);
        });

        $repository->people_read_at = now();
        $repository->syncOriginalAttribute('people_read_at');
        $this->forget();
        $this->tellPeople(array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before)));
    }

    /**
     * Reads what somebody who just connected GitHub can open, where the stored lists cannot tell: internal repositories,
     * whose members nobody lists.
     */
    public function readFor(User $user): void
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId === 0 || ! $user->hasLinkedGitHub()) {
            return;
        }

        foreach (Repository::selectable()->withoutVisibilityScope()->where('github_visibility', GitHubVisibility::Internal)->get() as $repository) {
            foreach (array_keys($this->membersOfInternal($installationId, $repository, [$user])) as $githubId) {
                RepositoryPerson::query()->firstOrCreate(['repository_id' => $repository->id, 'github_id' => $githubId], ['permission' => RepositoryPermission::Read]);
                // The next read builds the list again, and must know this person too.
                Cache::forget(self::membersKey($repository));
            }
        }
    }

    /**
     * Records the person who adds a repository before the first read of it, so it is theirs to see at once.
     */
    public function rememberAdder(Repository $repository, User $user, RepositoryPermission $permission): void
    {
        if (! $user->hasLinkedGitHub()) {
            return;
        }

        RepositoryPerson::query()->updateOrCreate(['repository_id' => $repository->id, 'github_id' => $user->github_id], ['permission' => $permission]);
        $repository->update(['people_read_at' => now()]);
    }

    public function isRead(Repository $repository): bool
    {
        return $repository->people_read_at !== null && $repository->people_read_at->greaterThanOrEqualTo(now()->subHours(self::VALID_HOURS));
    }

    /**
     * The members of an internal repository, asked about again once an hour. They may read it: GitHub lists whoever may do
     * more as a collaborator, so what somebody could do as a collaborator never outlives the list. Only a complete answer
     * is kept, so a failed read fails the whole read.
     *
     * @param  Closure(): array<int, RepositoryPermission>  $read
     * @return array<int, RepositoryPermission>
     */
    private function rememberedMembers(Repository $repository, Closure $read): array
    {
        /** @var list<int> $memberIds */
        $memberIds = Cache::remember(self::membersKey($repository), now()->addMinutes(self::INTERNAL_MINUTES), fn (): array => array_keys($read()));

        return array_fill_keys($memberIds, RepositoryPermission::Read);
    }

    private static function membersKey(Repository $repository): string
    {
        return "repository-people:internal:{$repository->id}";
    }

    /**
     * An internal repository is open to every member of the enterprise, whom GitHub does not list as its collaborators.
     *
     * @param  iterable<User>  $users
     * @return array<int, RepositoryPermission>
     */
    private function membersOfInternal(int $installationId, Repository $repository, iterable $users): array
    {
        $members = [];

        foreach ($users as $user) {
            $answer = $this->github->collaboratorPermission($installationId, $repository->github_full_name, (string) $user->github_login);
            $permission = RepositoryPermission::fromGitHub((array) data_get($answer, 'user.permissions', []));

            // The login may belong to another account by now, so the id in the answer decides.
            if ($permission !== null && (int) data_get($answer, 'user.id') === (int) $user->github_id) {
                $members[(int) $user->github_id] = $permission;
            }
        }

        return $members;
    }

    /**
     * Open pages of the people whose access changed load their repositories again.
     *
     * @param  list<int|string>  $githubIds
     */
    private function tellPeople(array $githubIds): void
    {
        foreach ($githubIds === [] ? [] : User::query()->whereIn('github_id', $githubIds)->get() as $user) {
            try {
                RemoteAudience::forUser($user, ['repositories', 'repositoryAccess', 'repos'])->notify();
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @return array<string, RepositoryPermission>
     */
    private function permissions(User $user): array
    {
        if (! $user->hasLinkedGitHub()) {
            return [];
        }

        $this->forgetWhenOld();

        return $this->visible["{$user->id}:{$user->github_id}"] ??= Repository::query()
            ->withoutVisibilityScope()
            ->toBase()
            ->leftJoin('repository_people', fn ($join) => $join
                ->on('repository_people.repository_id', '=', 'repositories.id')
                ->where('repository_people.github_id', $user->github_id)
                ->where('repositories.people_read_at', '>=', now()->subHours(self::VALID_HOURS)))
            ->where(fn ($open) => $open->whereNotNull('repository_people.id')->orWhere('repositories.github_visibility', GitHubVisibility::Public->value))
            ->pluck('repository_people.permission', 'repositories.slug')
            ->map(fn (mixed $permission): RepositoryPermission => RepositoryPermission::tryFrom((string) $permission) ?? RepositoryPermission::Read)
            ->all();
    }

    /** @return list<string> */
    private function openSlugs(User $user): array
    {
        return [...array_map(strval(...), array_keys($this->permissions($user))), ...self::NO_REPOSITORY];
    }

    /** @return list<string> */
    private function knownSlugs(): array
    {
        $this->forgetWhenOld();

        return $this->known ??= array_values(Repository::query()->withoutVisibilityScope()->pluck('slug')->map(strval(...))->all());
    }

    /** @return list<string> */
    private function familySlugs(Thread $thread): array
    {
        $rootId = $thread->root_thread_id ?? $thread->id;
        $family = DB::table('threads')->where('id', $rootId)->orWhere('root_thread_id', $rootId);
        $extras = DB::table('thread_repositories')->whereIn('thread_id', (clone $family)->select('id'))->select('repo');

        return array_values(array_unique([(string) $thread->repo, ...$family->select('repo')->union($extras)->pluck('repo')->map(strval(...))->all()]));
    }
}
