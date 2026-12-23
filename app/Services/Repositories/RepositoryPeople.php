<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryEntry;
use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\ThreadAccess;
use Carbon\CarbonImmutable;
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

    /** @var list<string>|null */
    private ?array $unread = null;

    /** @var array<int, list<string>> the repositories of the thread families that a list read at once, by root id */
    private array $families = [];

    /** @var array<int, list<string>> what these families hold from elsewhere, by root id */
    private array $reads = [];

    /** @var array<int, list<string>> what a pull request of these families would tell too much about, by root id */
    private array $closed = [];

    private ?CarbonImmutable $rememberedSince = null;

    public function __construct(private readonly AppService $github) {}

    /** Drops what this request or job remembers, after a change to a repository or its people. */
    public function forget(): void
    {
        $this->visible = [];
        $this->known = null;
        $this->unread = null;
        $this->families = [];
        $this->reads = [];
        $this->closed = [];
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

        return in_array($slug, $this->unreadSlugs(), true) ? RepositoryEntry::NotReadYet : RepositoryEntry::Closed;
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
     * Hides the thread families in which any thread uses or read a repository that the person cannot open. A repository that was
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
            ->when($column === 'repository_read.repo', fn (QueryBuilder $reads) => $reads->join('thread_repository_reads as repository_read', 'repository_read.root_thread_id', '=', 'repository_thread.id'))
            ->whereNotIn($column, $open)
            ->where(fn (QueryBuilder $unowned) => $unowned
                ->whereIn($column, $known)
                ->orWhereNull('repository_root.owner_user_id')
                ->orWhere('repository_root.owner_user_id', '!=', $user->id));

        // MariaDB runs a UNION inside IN again for every row; from a derived table it runs once.
        $closedRoots = DB::query()->fromSub($families('repository_thread.repo')->union($families('family_repository.repo'))->union($families('repository_read.repo')), 'closed_roots')->select('id');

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

    /**
     * Every repository that the thread, its main thread or a sub-thread uses or read, also one that Yak no longer has.
     *
     * @return list<string>
     */
    public function repositoriesOfFamily(Thread $thread): array
    {
        return array_values(array_diff($this->familySlugs($thread), self::NO_REPOSITORY));
    }

    /**
     * Which of the `$known` repositories would become known to somebody who cannot open them, when text of them goes into a
     * team thread with these repositories. Yak shows that thread to whoever can open all of them. GitHub shows its
     * pull requests to everybody who can open the repository of each, also to people without a Yak account.
     *
     * @param  list<string>  $changed  the repositories that get a pull request
     * @param  list<string>  $context
     * @param  list<string>  $known
     * @return list<string>
     */
    public function closedToReadersOf(array $changed, array $context, array $known): array
    {
        if ($known === []) {
            return [];
        }

        $target = Repository::query()->withoutVisibilityScope()->where('is_workspace', false)->whereIn('slug', [...$changed, ...$context])->get();
        $published = $target->whereIn('slug', $changed);
        $viewers = User::query();
        $target->each(fn (Repository $repository) => $this->scopePeople($viewers, $repository));

        return array_values(array_filter($known, function (string $slug) use ($published, $viewers): bool {
            $repository = Repository::query()->withoutVisibilityScope()->where('slug', $slug)->first();

            // Nobody can be checked for a repository that Yak no longer has.
            if ($repository === null) {
                return true;
            }

            if ($repository->github_visibility === GitHubVisibility::Public) {
                return false;
            }

            // Yak knows only some of the people who can open an internal repository, and everybody opens a public one.
            if ($published->contains(fn (Repository $open): bool => $open->github_visibility !== GitHubVisibility::Private && ($open->github_visibility !== GitHubVisibility::Internal || $repository->github_visibility !== GitHubVisibility::Internal))) {
                return true;
            }

            $able = $this->isRead($repository) ? $repository->people()->pluck('github_id')->all() : [];

            return (clone $viewers)->where(fn (Builder $unable) => $unable->whereNull('github_id')->orWhereNotIn('github_id', $able))->exists()
                || RepositoryPerson::query()->whereIn('repository_id', $published->modelKeys())->whereNotIn('github_id', $able)->exists();
        }));
    }

    /**
     * Text of the `$source` family goes into another thread, whose family then follows the rules of these repositories too.
     */
    public function rememberReads(Thread $reader, Thread $source): void
    {
        $this->remember($reader, $this->repositoriesOfFamily($source));
    }

    /**
     * A thread that continues or replaces another keeps what the first one read elsewhere. An idea holds text of every
     * repository it added. It is no idea any more once its work goes on elsewhere, so it records them for itself too, for
     * a thread that continues it later.
     */
    public function copyReads(Thread $from, Thread $to): void
    {
        if ($from->rootThread()->is_idea) {
            $this->rememberReads($from, $from);
        }

        $this->remember($to, $this->readsOf($from));
    }

    /**
     * The repositories that a pull request of the thread's family would tell somebody on GitHub about who cannot open them.
     * Only text that came from elsewhere counts, as in the build of an idea. A family without a repository opens none.
     *
     * @return list<string>
     */
    public function closedToPullRequestReaders(Thread $thread): array
    {
        $known = $this->readsOf($thread);

        if ($known === []) {
            return [];
        }

        if (isset($this->closed[self::rootId($thread)])) {
            return $this->closed[self::rootId($thread)];
        }

        $family = Thread::query()->withoutGlobalScopes()->where(fn (Builder $members) => $members->whereKey(self::rootId($thread))->orWhere('root_thread_id', self::rootId($thread)));
        $changed = ThreadRepository::query()->whereIn('thread_id', $family->select('id'))->where('role', '!=', RepositoryRole::Context)->whereNotIn('repo', self::NO_REPOSITORY)->distinct()->pluck('repo')->map(strval(...))->all();

        return $this->closed[self::rootId($thread)] = $changed === [] ? [] : $this->closedToReadersOf(array_values($changed), [], $known);
    }

    /**
     * The repositories whose text the thread's family holds from elsewhere.
     *
     * @return list<string>
     */
    public function readsOf(Thread $thread): array
    {
        // A preview asks about a thread that is not saved.
        if (! $thread->exists) {
            return [];
        }

        $this->forgetWhenOld();

        return $this->reads[self::rootId($thread)] ??= array_values(DB::table('thread_repository_reads')->where('root_thread_id', self::rootId($thread))->pluck('repo')->map(strval(...))->all());
    }

    /** @param  list<string>  $slugs */
    private function remember(Thread $reader, array $slugs): void
    {
        $rootId = self::rootId($reader);
        DB::table('thread_repository_reads')->insertOrIgnore(array_map(fn (string $slug): array => ['root_thread_id' => $rootId, 'repo' => $slug], $slugs));
        unset($this->families[$rootId], $this->reads[$rootId], $this->closed[$rootId]);
    }

    /** Whether the first thread's family works in every repository of the second one's, so it learns of no other. */
    public function coversRepositories(Thread $thread, Thread $other): bool
    {
        return array_diff($this->familySlugs($other), $this->familySlugs($thread), self::NO_REPOSITORY) === [];
    }

    /** Whether the thread's whole family works in this one repository and nowhere else, not in files without a repository either. */
    public function worksOnlyIn(Thread $thread, string $slug): bool
    {
        return $this->familySlugs($thread) === [$slug];
    }

    /**
     * Keeps the people who can open every repository of the thread's family.
     *
     * @param  Builder<User>  $people
     */
    public function scopePeopleOfThread(Builder $people, Thread $thread): void
    {
        $slugs = $this->repositoriesOfFamily($thread);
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

        try {
            $this->readPeopleOf($repository, $installationId);
            Cache::forget(self::readFailedKey($repository->slug));
        } catch (Throwable $exception) {
            $this->rememberFailedRead($repository);

            throw $exception;
        }
    }

    /** Also for a read that the queue stopped because it took too long, which throws nothing here. */
    public function rememberFailedRead(Repository $repository): void
    {
        Cache::put(self::readFailedKey($repository->slug), true, now()->addMinutes(self::LATE_MINUTES));
    }

    /** Whether the last read of the repository failed, so nobody can say when Yak will know who can open it. */
    public function hasReadFailed(string $slug): bool
    {
        return Cache::has(self::readFailedKey($slug));
    }

    private static function readFailedKey(string $slug): string
    {
        return 'repository-people:failed:' . md5($slug);
    }

    private function readPeopleOf(Repository $repository, int $installationId): void
    {
        // Without this, an internal repository with a new address reads as a private one and loses its members.
        app(RepositoryVisibility::class)->ensureKnown($repository);
        $before = $repository->people()->pluck('permission', 'github_id')->map(fn (RepositoryPermission $permission): string => $permission->value)->all();
        $people = $this->github->repositoryCollaborators($installationId, $repository->github_full_name);

        // Someone always administers a repository, so an empty list is a wrong answer and must not close it for everyone.
        if ($people === []) {
            throw new RuntimeException("GitHub named nobody who can open {$repository->github_full_name}.");
        }

        $isInternal = $repository->github_visibility === GitHubVisibility::Internal;
        $isMembersReadDue = $isInternal && ! Cache::has(self::membersKey($repository));

        // Between two reads of the members everybody known stays. They may read: GitHub lists whoever may do more as a
        // collaborator, so what somebody could do as a collaborator never outlives the list.
        if ($isInternal) {
            $members = $isMembersReadDue ? $this->membersOfInternal($installationId, $repository, User::query()->whereNotNull('github_id')->get()->reject(fn (User $user): bool => isset($people[(int) $user->github_id]))) : $before;
            $people += array_fill_keys(array_keys($members), RepositoryPermission::Read);
        }

        $after = array_map(fn (RepositoryPermission $permission): string => $permission->value, $people);

        DB::transaction(function () use ($repository, $before, $after): void {
            // Only people who were there before the read, so somebody who connected GitHub in the meantime stays.
            foreach (array_chunk(array_keys(array_diff_key($before, $after)), 500) as $githubIds) {
                $repository->people()->whereIn('github_id', $githubIds)->delete();
            }

            foreach (array_chunk($after, 500, true) as $chunk) {
                RepositoryPerson::query()->upsert(array_map(fn (int $githubId, string $permission): array => ['repository_id' => $repository->id, 'github_id' => $githubId, 'permission' => $permission], array_keys($chunk), array_values($chunk)), ['repository_id', 'github_id'], ['permission']);
            }

            Repository::query()->withoutVisibilityScope()->whereKey($repository->id)->toBase()->update(['people_read_at' => now()]);
        });

        // Marked after a complete read only, so a failed one is tried again. Another visibility than internal keeps no members.
        if ($isMembersReadDue) {
            Cache::put(self::membersKey($repository), true, now()->addMinutes(self::INTERNAL_MINUTES));
        } elseif (! $isInternal) {
            Cache::forget(self::membersKey($repository));
        }

        $repository->people_read_at = now();
        $repository->syncOriginalAttribute('people_read_at');
        $this->forget();
        $this->tellPeople(array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before)));
    }

    /**
     * Reads what somebody who just connected GitHub, or asks Yak to look again, can open, where the stored lists cannot
     * tell: internal repositories, whose members nobody lists.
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

    /** Set while the members of an internal repository were read less than an hour ago. */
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

    /** @return list<string> the repositories that Yak has not read, or not for so long that the read counts no more */
    private function unreadSlugs(): array
    {
        $this->forgetWhenOld();

        return $this->unread ??= array_values(Repository::query()->withoutVisibilityScope()->get(['id', 'slug', 'people_read_at'])->reject($this->isRead(...))->map(fn (Repository $repository): string => $repository->slug)->all());
    }

    /** @return list<string> */
    private function knownSlugs(): array
    {
        $this->forgetWhenOld();

        return $this->known ??= array_values(Repository::query()->withoutVisibilityScope()->pluck('slug')->map(strval(...))->all());
    }

    /**
     * Reads the repositories of these threads in one query, for a list that asks {@see canSeeThread()} about each of them.
     *
     * @param  iterable<Thread|null>  $threads
     */
    public function readFamilies(iterable $threads): void
    {
        $this->forgetWhenOld();
        $this->families = $this->slugsOfFamilies(array_values(collect($threads)->filter()->map(self::rootId(...))->unique()->all())) + $this->families;
    }

    /** @return list<string> */
    private function familySlugs(Thread $thread): array
    {
        $rootId = self::rootId($thread);
        $slugs = $this->families[$rootId] ?? $this->slugsOfFamilies([$rootId])[$rootId] ?? [];

        return array_values(array_unique([(string) $thread->repo, ...$slugs]));
    }

    private static function rootId(Thread $thread): int
    {
        return $thread->root_thread_id ?? $thread->id;
    }

    /**
     * @param  list<int>  $rootIds
     * @return array<int, list<string>>
     */
    private function slugsOfFamilies(array $rootIds): array
    {
        if ($rootIds === []) {
            return [];
        }

        $family = DB::table('threads')->where(fn (QueryBuilder $members) => $members->whereIn('threads.id', $rootIds)->orWhereIn('threads.root_thread_id', $rootIds));
        $root = 'coalesce(threads.root_thread_id, threads.id) as root_id';
        $extras = (clone $family)->join('thread_repositories', 'thread_repositories.thread_id', '=', 'threads.id')->selectRaw("{$root}, thread_repositories.repo as slug, 0 as is_read");
        $reads = DB::table('thread_repository_reads')->whereIn('root_thread_id', $rootIds)->selectRaw('root_thread_id as root_id, repo as slug, 1 as is_read');
        $slugs = [];
        $this->reads = array_fill_keys($rootIds, []) + $this->reads;

        foreach ($family->selectRaw("{$root}, threads.repo as slug, 0 as is_read")->union($extras)->union($reads)->get() as $row) {
            $slugs[(int) $row->root_id][] = (string) $row->slug;

            if ((int) $row->is_read === 1) {
                $this->reads[(int) $row->root_id][] = (string) $row->slug;
            }
        }

        return $slugs;
    }
}
