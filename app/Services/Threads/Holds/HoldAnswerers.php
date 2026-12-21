<?php

namespace App\Services\Threads\Holds;

use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Arr;

/**
 * Who may answer a held step: people who can see the thread and, as far as the cache knows, write to its repository.
 * Where nobody who can see the thread can have write access (a workspace thread, a person without a linked GitHub account or
 * with read access alone on a private thread whose people are all known not to write), the people who may drive the thread answer instead.
 * Never asks GitHub, so a request can call it; {@see refreshSoon()} keeps the cache fresh while a step is held.
 */
class HoldAnswerers
{
    public static function canAnswer(Thread $thread, User $user): bool
    {
        $repository = self::repository($thread);

        if (! app(ThreadAccess::class)->canSee($user, $thread)) {
            return false;
        }

        if (self::nobodyCanWrite($thread, $repository)) {
            return app(ThreadAccess::class)->canDrive($user, $thread);
        }

        return $repository !== null && GitHubWriteAccess::isCachedWrite($repository, $user);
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
     * The thread's people who may answer, the owner first.
     *
     * @return list<User>
     */
    public static function people(Thread $thread): array
    {
        $repository = self::repository($thread);
        $isFallback = self::nobodyCanWrite($thread, $repository);
        $access = app(ThreadAccess::class);

        /** @var list<User> $answerers */
        $answerers = array_values(array_filter(
            self::threadPeople($thread),
            fn (User $person): bool => $isFallback ? $access->canDrive($person, $thread) : $repository !== null && GitHubWriteAccess::isCachedWrite($repository, $person),
        ));

        return $answerers;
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
     * Asks GitHub in the background for the write access of the thread's owner and participants. Until the answers
     * land, an answer that has gone stale still counts.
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
