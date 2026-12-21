<?php

namespace App\Services\Threads\Holds;

use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Arr;

/**
 * Who may answer a held step: people who can see the thread and, as far as the cache knows, write to its repository.
 * Where nobody who could see the thread could write when the step was held (a workspace thread, or a private thread
 * whose people were all unlinked or read only), the people who could drive the thread then answer instead, as long as
 * they still may drive it. Both are stored on the hold, so changing the visibility or the shares later hands the
 * answer to nobody new. Never asks GitHub, so a request
 * can call it; {@see refreshSoon()} keeps the cache fresh while a step is held.
 */
class HoldAnswerers
{
    public const string WRITERS = 'writers';

    public const string DRIVERS = 'drivers';

    /**
     * Whether the person may answer: a strict read of the cache, where a stale answer is no.
     */
    public static function canAnswer(Thread $thread, User $user): bool
    {
        return self::mayAnswer($thread, $user, self::rule($thread), self::repository($thread), isStrict: true);
    }

    /**
     * First names of the thread's people who may answer, the owner first.
     *
     * @return list<string>
     */
    public static function names(Thread $thread): array
    {
        return array_map(fn (User $person): string => explode(' ', trim($person->name))[0], self::people($thread));
    }

    /**
     * For display: the thread's people who may answer, the owner first. A `write` gone stale while it is being read
     * again still shows.
     *
     * @return list<User>
     */
    public static function people(Thread $thread): array
    {
        $rule = self::rule($thread);
        $repository = self::repository($thread);

        return array_values(array_filter(self::threadPeople($thread), fn (User $person): bool => self::mayAnswer($thread, $person, $rule, $repository, isStrict: false)));
    }

    /**
     * For display (Needs you): whether the held step waits for this person.
     */
    public static function waitsFor(Thread $thread, User $user): bool
    {
        return self::mayAnswer($thread, $user, self::rule($thread), self::repository($thread), isStrict: false);
    }

    /**
     * Checked again when an answer reaches Claude: its author must still be allowed to answer. If not, the steps it
     * answers open again and the message waits like any other.
     */
    public static function keepsAnswer(Thread $thread, string $messageUuid, ?int $authorUserId): bool
    {
        $author = $authorUserId === null ? null : User::query()->find($authorUserId);

        if ($author !== null && self::canAnswer($thread, $author)) {
            return true;
        }

        app(StepHolds::class)->reopenBoundTo($thread->id, $messageUuid);

        return false;
    }

    /**
     * The refusal of a message or button that must wait for a held step's answer.
     */
    public static function refusal(Thread $thread): ThreadActionRefused
    {
        $names = self::names($thread);

        return ThreadActionRefused::because(ThreadActionRefused::HOLD_OPEN, 'Waits for ' . ($names === [] ? 'someone with write access' : Arr::join($names, ', ', ' and ')));
    }

    /**
     * Who may answer a step held now: the people who may drive the thread where nobody who can see it can have write
     * access, else the writers.
     *
     * @return array{answerable_by: self::WRITERS|self::DRIVERS, answerer_ids: list<int>|null}
     */
    public static function forNewHold(Thread $thread): array
    {
        if (! self::nobodyCanWrite($thread, self::repository($thread))) {
            return ['answerable_by' => self::WRITERS, 'answerer_ids' => null];
        }

        $access = app(ThreadAccess::class);
        $ids = $access->peopleWhoCanSee($thread)->get()->filter(fn (User $person): bool => $access->canDrive($person, $thread))->pluck('id')->map(intval(...))->values()->all();
        $ids = array_values($ids);

        return ['answerable_by' => self::DRIVERS, 'answerer_ids' => $ids];
    }

    /**
     * Asks GitHub in the background for the write access of the thread's owner and participants.
     */
    public static function refreshSoon(Thread $thread): void
    {
        $repository = self::repository($thread);

        if ($repository === null || ! self::hasGitHubSide($repository)) {
            return;
        }

        foreach (self::threadPeople($thread) as $person) {
            if ($person->hasLinkedGitHub()) {
                RemoteRead::markRefreshing(GitHubWriteAccess::readKey($repository, $person));
            }
        }

        RefreshHoldAnswerersJob::dispatch($thread->id)->afterCommit();
    }

    /**
     * The owner first, then everybody who took part.
     *
     * @return list<User>
     */
    public static function threadPeople(Thread $thread): array
    {
        $ownerId = $thread->effectiveOwnerUserId();
        $participantIds = $thread->participants()->pluck('user_id');
        $people = User::query()->whereIn('id', $participantIds->concat([$ownerId])->filter()->unique()->all())->get()->keyBy('id');

        /** @var list<User> $ordered */
        $ordered = collect([$ownerId])->merge($participantIds)->filter()->unique()
            ->map(fn (int $id): ?User => $people->get($id))
            ->filter()->values()->all();

        return $ordered;
    }

    /**
     * @param  array{0: self::WRITERS|self::DRIVERS, 1: list<int>|null}  $rule
     */
    private static function mayAnswer(Thread $thread, User $user, array $rule, ?Repository $repository, bool $isStrict): bool
    {
        $access = app(ThreadAccess::class);

        if (! $access->canSee($user, $thread)) {
            return false;
        }

        if ($rule[0] === self::DRIVERS) {
            return ($rule[1] === null || in_array($user->id, $rule[1], true)) && $access->canDrive($user, $thread);
        }

        if ($repository === null) {
            return false;
        }

        return $isStrict ? GitHubWriteAccess::isCachedWrite($repository, $user) : GitHubWriteAccess::isShownAsWriter($repository, $user);
    }

    /**
     * The stored rule of the open holds: writers when any of them asks for writers, else the drivers every one of them
     * named. Without an open hold (an allowance being taken back), the newest hold's rule; without any hold, the drivers
     * of a workspace thread.
     *
     * @return array{0: self::WRITERS|self::DRIVERS, 1: list<int>|null}
     */
    private static function rule(Thread $thread): array
    {
        $holds = StepHold::query()->where('thread_id', $thread->id)->whereNull('answer')->get(['answerable_by', 'answerer_ids']);

        if ($holds->isEmpty()) {
            $holds = StepHold::query()->where('thread_id', $thread->id)->latest('id')->limit(1)->get(['answerable_by', 'answerer_ids']);
        }

        if ($holds->isEmpty()) {
            $repository = self::repository($thread);

            return [$repository === null || ! self::hasGitHubSide($repository) ? self::DRIVERS : self::WRITERS, null];
        }

        if ($holds->contains(fn (StepHold $hold): bool => $hold->answerable_by !== self::DRIVERS)) {
            return [self::WRITERS, null];
        }

        $lists = $holds->map(fn (StepHold $hold): array => $hold->answerer_ids ?? [])->values()->all();

        return [self::DRIVERS, count($lists) === 1 ? $lists[0] : array_values(array_intersect(...$lists))];
    }

    private static function nobodyCanWrite(Thread $thread, ?Repository $repository): bool
    {
        if ($repository === null || ! self::hasGitHubSide($repository)) {
            return true;
        }

        // A teammate who can write may still open a team thread.
        if ($thread->effectiveVisibility() === ThreadVisibility::Team) {
            return false;
        }

        return app(ThreadAccess::class)->peopleWhoCanSee($thread)->get()
            ->every(fn (User $person): bool => ! $person->hasLinkedGitHub() || GitHubWriteAccess::cachedAccess($repository, $person) === 'read');
    }

    private static function hasGitHubSide(Repository $repository): bool
    {
        return ! $repository->is_workspace && $repository->slug !== Repository::WORKSPACE_SLUG;
    }

    private static function repository(Thread $thread): ?Repository
    {
        return $thread->hasRepository() ? Repository::query()->where('slug', $thread->repo)->first() : null;
    }
}
