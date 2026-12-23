<?php

namespace App\Services\Automations;

use App\Enums\RepositoryEntry;
use App\Enums\RepositoryMode;
use App\Http\Resources\AutomationBoard\BoardRunsData;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationEffect;
use App\Models\AutomationRun;
use App\Models\AutomationVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who sees and who changes an automation. One for the team is visible to everybody. A private one
 * is visible to the person it acts for; an admin sees only its name and its switch, and may turn it off and delete it.
 *
 * Whoever cannot open a repository on GitHub does not see an automation that names it, unless they made it. An automation
 * for all repositories stays visible, and its runs, memory, effects and repository names leave out what the viewer cannot open.
 * A run works with the access of the person it acts for.
 */
class AutomationAccess
{
    public function __construct(private readonly ThreadAccess $threads, private readonly RepositoryPeople $people) {}

    /**
     * Everything the person may see in a list, also when it is only a name: {@see mayReadDetails()} says which.
     *
     * @param  Builder<Automation>  $query
     * @return Builder<Automation>
     */
    public function visibleTo(Builder $query, User $user): Builder
    {
        return $query
            ->where(fn (Builder $inner) => $inner
                ->where('created_by_user_id', $user->id)
                ->orWhere(fn (Builder $team) => $team->where('is_draft', false)->when(! $user->isAdmin(), fn (Builder $open) => $open->where('is_private', false))))
            ->whereNotIn('automations.id', Automation::query()->where('repository_mode', '!=', RepositoryMode::All->value)->get(['id', 'repository', 'repositories', 'repository_mode', 'created_by_user_id'])
                ->filter(fn (Automation $automation): bool => $this->namesClosedRepository($automation, $user))->modelKeys());
    }

    /**
     * Whether the automation names a repository that the person cannot open, so it is not theirs to see. Its maker still sees it.
     */
    public function namesClosedRepository(Automation $automation, User $user): bool
    {
        return $automation->repository_mode !== RepositoryMode::All
            && $automation->created_by_user_id !== $user->id
            && array_any($automation->repositories ?: array_filter([$automation->repository]), fn (string $slug): bool => ! $this->people->canSeeSlug($user, $slug));
    }

    public function mayOpenRepository(User $user, ?string $slug): bool
    {
        return $slug === null || $this->people->canSeeSlug($user, $slug);
    }

    /**
     * The effects that the person may read and undo. An effect belongs to the repository of its run and to the one it
     * touched: a thread, a pull request or a label there.
     *
     * @param  Collection<int, AutomationEffect>  $effects
     * @return Collection<int, AutomationEffect>
     */
    public function openEffects(User $user, Collection $effects): Collection
    {
        $threads = Thread::query()->withoutGlobalScopes()->whereIn('public_id', $effects->where('subject_type', 'thread')->pluck('subject_ref'))->get()->keyBy('public_id');
        $this->people->readFamilies($threads);
        $repositories = Repository::query()->withoutVisibilityScope()->whereIn('github_full_name', $effects->map(AutomationLedger::repositoryNameOf(...))->filter()->unique())->get()->groupBy('github_full_name');

        return $effects->loadMissing('run')->filter(function (AutomationEffect $effect) use ($user, $threads, $repositories): bool {
            $thread = $threads->get($effect->subject_ref);

            return $this->mayOpenRepository($user, $effect->run?->repository)
                && ($thread === null || $this->people->canSeeThread($user, $thread))
                && ($repositories->get((string) AutomationLedger::repositoryNameOf($effect))?->every(fn (Repository $repository): bool => $this->people->canSee($user, $repository)) ?? true);
        })->values();
    }

    /** What a run wrote about a version of the card stays with the people who may read that run. */
    public function openNote(AutomationVersion $version, User $viewer): ?string
    {
        $run = $version->sourceRun;

        return $this->mayOpenRepository($viewer, $run?->repository) && BoardRunsData::mayRead($run, $viewer) ? $version->note : null;
    }

    /** A draft belongs to the repository of its run and to the one it would start a thread in. */
    public function mayOpenDraft(User $user, AutomationDraft $draft): bool
    {
        $repository = $draft->payload['repo'] ?? null;

        return $this->mayOpenRepository($user, $draft->run?->repository) && (! is_string($repository) || $repository === '' || $this->mayOpenRepository($user, $repository));
    }

    /**
     * What the person may read of the repositories that something names: the ones they can open.
     *
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function openAmong(array $slugs, User $user): array
    {
        return array_values(array_filter($slugs, fn (string $slug): bool => $this->mayOpenRepository($user, $slug)));
    }

    /**
     * The card of a version without the repositories that the viewer cannot open.
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    public function openCard(array $card, User $viewer): array
    {
        $open = fn (mixed $slugs): array => is_array($slugs) ? array_intersect_key($slugs, array_flip($this->openAmong(array_map(strval(...), array_keys($slugs)), $viewer))) : [];
        $guardrails = is_array($card['guardrails'] ?? null) ? $card['guardrails'] : null;

        return [
            ...$card,
            ...(is_string($card['repository'] ?? null) && ! $this->mayOpenRepository($viewer, $card['repository']) ? ['repository' => null] : []),
            ...(is_array($card['repositories'] ?? null) ? ['repositories' => $this->openAmong(array_values(array_filter($card['repositories'], is_string(...))), $viewer)] : []),
            ...(is_array($card['repository_notes'] ?? null) ? ['repository_notes' => $open($card['repository_notes'])] : []),
            ...($guardrails !== null && isset($guardrails['repositories']) ? ['guardrails' => [...$guardrails, 'repositories' => $open($guardrails['repositories'])]] : []),
        ];
    }

    /**
     * Keeps the rows of a repository that the person can open. Rows without a repository stay.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $rows
     * @return Builder<TModel>
     */
    public function onlyOpen(Builder $rows, string $column, User $user): Builder
    {
        $this->people->scopeSlugColumn($rows, $column, $user);

        return $rows;
    }

    /**
     * The runs of the automation in repositories that the viewer can open.
     *
     * @return Builder<AutomationRun>
     */
    public function openRuns(Automation $automation, User $viewer): Builder
    {
        return $this->onlyOpen(AutomationRun::query()->where('automation_id', $automation->id), 'automation_runs.repository', $viewer);
    }

    /**
     * Whether the person whom the automation acts for can open the repository. An automation that acts for nobody keeps every repository.
     *
     * @param  User|null  $pressedBy  who tries a draft that nobody turned on yet
     */
    public function actorCanOpen(Automation $automation, ?string $slug, ?User $pressedBy = null): bool
    {
        $actor = $automation->created_by_user_id !== null ? $automation->createdBy : ($automation->is_draft ? $pressedBy : null);

        return $actor === null || $this->mayOpenRepository($actor, $slug);
    }

    /** Yak has not read yet who can open the repository, so nobody knows whether the person it acts for can. */
    public function isNotReadForActor(Automation $automation, ?string $slug): bool
    {
        $actor = $automation->createdBy;

        return $actor !== null && $slug !== null && $this->people->entry($actor, $slug) === RepositoryEntry::NotReadYet;
    }

    /** The same while the first read is still to come, as in the minutes after the release that began to ask GitHub. */
    public function awaitsFirstRead(Automation $automation, ?string $slug): bool
    {
        return $slug !== null && $this->isNotReadForActor($automation, $slug) && ! $this->people->hasReadFailed($slug);
    }

    public function mayReadDetails(Automation $automation, User $user): bool
    {
        // A draft that a thread proposed belongs to nobody yet, so nothing in it is private to a person.
        return ! $automation->is_private || $automation->created_by_user_id === $user->id || ($automation->is_draft && $automation->created_by_user_id === null);
    }

    /**
     * Whether the person may change it, try it and turn it on. Nobody can do that with something they may not read.
     */
    public function canChange(Automation $automation, User $user): bool
    {
        return $this->canStop($automation, $user) && $this->mayReadDetails($automation, $user);
    }

    /**
     * Whether the person may keep it to themselves. Nobody can hide the automation of somebody else from the team.
     */
    public function mayMakePrivate(Automation $automation, User $user): bool
    {
        return $automation->created_by_user_id === null || $automation->created_by_user_id === $user->id;
    }

    /**
     * Whether the person may turn it off and delete it.
     */
    public function canStop(Automation $automation, User $user): bool
    {
        if ($this->namesClosedRepository($automation, $user)) {
            return false;
        }

        if ($user->isAdmin() || $automation->created_by_user_id === $user->id) {
            return true;
        }

        // A draft that a thread proposed belongs to nobody yet: whoever may open that thread may turn it on.
        $thread = $automation->created_by_user_id === null && $automation->thread_id !== null ? Thread::query()->find($automation->thread_id) : null;

        return $thread !== null && $this->threads->canSee($user, $thread);
    }
}
