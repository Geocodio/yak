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
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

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

    /** The intent of the fixed message that takes an allowance back. */
    public const string NARROWING_INTENT = 'allowed_list';

    /** Not known yet: someone's write access was not cached when the step was held. Nobody answers until the job sets the rule. */
    public const string PENDING = 'pending';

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
     * {@see waitsFor()} for a list of threads, whose open holds and repository the caller read for all of them at once.
     *
     * @param  SupportCollection<int, StepHold>  $openHolds  at least one
     */
    public static function openHoldsWaitFor(Thread $thread, User $user, SupportCollection $openHolds, ?Repository $repository): bool
    {
        return self::mayAnswer($thread, $user, self::ruleOf($openHolds), $repository, isStrict: false);
    }

    /**
     * Checked again when an answer reaches Claude: its author must still be allowed to answer the steps it is bound to.
     * If not, those steps open again, the allowance the answer gave goes, and the message waits like any other.
     */
    public static function keepsAnswer(Thread $thread, string $messageUuid, ?int $authorUserId): bool
    {
        $author = $authorUserId === null ? null : User::query()->find($authorUserId);

        if ($author !== null && self::mayAnswer($thread, $author, self::rule($thread, $messageUuid), self::repository($thread), isStrict: true)) {
            return true;
        }

        DB::transaction(fn () => app(StepHolds::class)->reopenBoundTo($thread->id, $messageUuid));

        return false;
    }

    /**
     * Whether the message takes an allowance back, from a person who may answer: it only narrows what Claude may do,
     * so it passes the gate of a held step without answering it.
     */
    public static function narrowsPermission(Thread $thread, ?string $intent, ?int $authorUserId): bool
    {
        if ($intent !== self::NARROWING_INTENT || $authorUserId === null || ($author = User::query()->find($authorUserId)) === null) {
            return false;
        }

        return self::canAnswer($thread, $author);
    }

    /**
     * The refusal of a message or button that must wait for a held step's answer. A person the card lists as an
     * answerer is sent to its answers rather than told that it waits for them.
     */
    public static function refusal(Thread $thread, ?User $user = null): ThreadActionRefused
    {
        if ($user !== null && self::waitsFor($thread, $user)) {
            return ThreadActionRefused::because(ThreadActionRefused::HOLD_OPEN, 'Answer the held step first.');
        }

        $names = self::names($thread);

        return ThreadActionRefused::because(ThreadActionRefused::HOLD_OPEN, 'Waits for ' . ($names === [] ? 'someone with write access' : Arr::join($names, ', ', ' and ')));
    }

    /**
     * Whether nobody may answer yet because the access of someone who can see the thread is still being read.
     */
    public static function isCheckingAccess(Thread $thread): bool
    {
        return self::rule($thread)[0] === self::PENDING;
    }

    /**
     * Whether this person's own right to answer is not known yet: the rule waits, or their write access is still being read.
     */
    public static function isCheckingAccessOf(Thread $thread, User $user): bool
    {
        $repository = self::repository($thread);

        return self::isCheckingAccess($thread)
            || ($repository !== null && self::rule($thread)[0] === self::WRITERS && $user->hasLinkedGitHub() && GitHubWriteAccess::cachedAccess($repository, $user) === null);
    }

    /**
     * Who may answer a step held now: the people who may drive the thread where nobody who can see it can have write
     * access, else the writers. When the access of someone who can see a private thread is not cached, it is not known
     * yet: the rule waits for {@see settlePending()}.
     *
     * @return array{answerable_by: self::WRITERS|self::DRIVERS|self::PENDING, answerer_ids: list<int>|null}
     */
    public static function forNewHold(Thread $thread): array
    {
        $repository = self::repository($thread);
        $access = app(ThreadAccess::class);

        if ($repository !== null && self::hasGitHubSide($repository) && $thread->effectiveVisibility() !== ThreadVisibility::Team) {
            $seeing = $access->peopleWhoCanSee($thread)->get();

            // The people who could see the thread now are kept, so the rule set later never reaches anyone shared in after.
            if ($seeing->contains(fn (User $person): bool => $person->hasLinkedGitHub() && GitHubWriteAccess::cachedAccess($repository, $person) === null)) {
                return ['answerable_by' => self::PENDING, 'answerer_ids' => self::driverIds($thread, $seeing)];
            }
        }

        if (! self::nobodyCanWrite($thread, $repository)) {
            return ['answerable_by' => self::WRITERS, 'answerer_ids' => null];
        }

        return ['answerable_by' => self::DRIVERS, 'answerer_ids' => self::driverIds($thread, $access->peopleWhoCanSee($thread)->get())];
    }

    /**
     * Sets the rule of the thread's pending holds once the access of the people kept on them is cached: writers when
     * any of them can write, else those of them who may still drive the thread. Run by the job that reads the access.
     */
    public static function settlePending(Thread $thread): void
    {
        $repository = self::repository($thread);
        $pending = StepHold::query()->where('thread_id', $thread->id)->where('answerable_by', self::PENDING)->get();

        if ($repository === null || $pending->isEmpty()) {
            return;
        }

        foreach ($pending as $hold) {
            $people = User::query()->whereIn('id', $hold->answerer_ids ?? [])->get();
            $linked = $people->filter(fn (User $person): bool => $person->hasLinkedGitHub());
            $known = $linked->map(fn (User $person): ?string => GitHubWriteAccess::cachedAccess($repository, $person));

            if ($known->contains('write')) {
                $hold->forceFill(['answerable_by' => self::WRITERS, 'answerer_ids' => null])->save();
            } elseif (! $known->contains(null)) {
                $hold->forceFill(['answerable_by' => self::DRIVERS])->save();
            }
        }

        app(StepHolds::class)->changed($thread);
    }

    /**
     * @param  SupportCollection<int, User>  $people
     * @return list<int>
     */
    private static function driverIds(Thread $thread, SupportCollection $people): array
    {
        $access = app(ThreadAccess::class);

        return array_values($people->filter(fn (User $person): bool => $access->canDrive($person, $thread))->map(fn (User $person): int => $person->id)->values()->all());
    }

    /**
     * The people whose write access decides who answers: the owner and participants, and on a private thread everyone
     * it is shared with.
     *
     * @return list<User>
     */
    public static function peopleToRead(Thread $thread): array
    {
        $people = self::threadPeople($thread);
        $known = array_map(fn (User $person): int => $person->id, $people);
        // The people a pending hold kept, even if they no longer see the thread: its rule is set from their access.
        $keptIds = StepHold::query()->where('thread_id', $thread->id)->where('answerable_by', self::PENDING)->pluck('answerer_ids')->flatten()->unique()->all();
        $others = User::query()->whereIn('id', $keptIds)->get();

        if ($thread->effectiveVisibility() !== ThreadVisibility::Team) {
            $others = $others->concat(app(ThreadAccess::class)->peopleWhoCanSee($thread)->get());
        }

        foreach ($others as $person) {
            if (! in_array($person->id, $known, true)) {
                $people[] = $person;
                $known[] = $person->id;
            }
        }

        return $people;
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

        foreach (self::peopleToRead($thread) as $person) {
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
     * @param  array{0: self::WRITERS|self::DRIVERS|self::PENDING, 1: list<int>|null}  $rule
     */
    private static function mayAnswer(Thread $thread, User $user, array $rule, ?Repository $repository, bool $isStrict): bool
    {
        $access = app(ThreadAccess::class);

        if (! $access->canSee($user, $thread)) {
            return false;
        }

        if ($rule[0] === self::PENDING) {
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
     * The stored rule of the holds an answer is bound to, or else of the open holds: pending when any of them is, writers
     * when any of them asks for writers, else the drivers every one of them named. Without an open hold (an allowance
     * being taken back), the newest hold's rule. Without any, or for a stop of the settings check, the rule of a step held now.
     *
     * @return array{0: self::WRITERS|self::DRIVERS|self::PENDING, 1: list<int>|null}
     */
    private static function rule(Thread $thread, ?string $messageUuid = null): array
    {
        $holds = $messageUuid === null ? collect() : StepHold::query()->where('thread_id', $thread->id)->where('reply_message_uuid', $messageUuid)->get(['answerable_by', 'answerer_ids']);

        if ($holds->isEmpty()) {
            $holds = StepHold::query()->where('thread_id', $thread->id)->whereNull('answer')->get(['answerable_by', 'answerer_ids']);
        }

        // A thread its settings check stopped waits for people now, so a step answered before says nothing about them.
        if ($holds->isEmpty() && ! SettingsBaseline::changedOnce($thread)) {
            $holds = StepHold::query()->where('thread_id', $thread->id)->where('answerable_by', '!=', self::PENDING)->latest('id')->limit(1)->get(['answerable_by', 'answerer_ids']);
        }

        if ($holds->isEmpty()) {
            $rule = self::forNewHold($thread);

            return [$rule['answerable_by'], $rule['answerer_ids']];
        }

        return self::ruleOf($holds);
    }

    /**
     * @param  SupportCollection<int, StepHold>  $holds
     * @return array{0: self::WRITERS|self::DRIVERS|self::PENDING, 1: list<int>|null}
     */
    private static function ruleOf(SupportCollection $holds): array
    {
        if ($holds->contains(fn (StepHold $hold): bool => $hold->answerable_by === self::PENDING)) {
            return [self::PENDING, null];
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
