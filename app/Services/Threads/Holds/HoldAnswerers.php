<?php

namespace App\Services\Threads\Holds;

use App\Exceptions\ThreadActionRefused;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Arr;

/**
 * Who may answer a held step: people who can see the thread and, as far as the cache knows, write to its repository.
 * Never asks GitHub, so a request can call it.
 */
class HoldAnswerers
{
    public static function canAnswer(Thread $thread, User $user): bool
    {
        $repository = self::repository($thread);

        return $repository !== null
            && app(ThreadAccess::class)->canSee($user, $thread)
            && GitHubWriteAccess::isCachedWrite($repository, $user);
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

        if ($repository === null) {
            return [];
        }

        $ownerId = $thread->effectiveOwnerUserId();
        $participantIds = $thread->participants()->pluck('user_id');
        $people = User::query()->whereIn('id', $participantIds->concat([$ownerId])->filter()->unique()->all())->get()->keyBy('id');

        /** @var list<User> $answerers */
        $answerers = collect([$ownerId])->merge($participantIds)->filter()->unique()
            ->map(fn (int $id): ?User => $people->get($id))
            ->filter(fn (?User $person): bool => $person !== null && GitHubWriteAccess::isCachedWrite($repository, $person))
            ->values()->all();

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

    private static function repository(Thread $thread): ?Repository
    {
        return $thread->hasRepository() ? Repository::query()->where('slug', $thread->repo)->first() : null;
    }
}
