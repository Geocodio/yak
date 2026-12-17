<?php

namespace App\Http\Resources;

use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\User;
use Closure;

/**
 * One person as the thread shows them: name, initials, picture and a colour
 * that is stable per thread. Mirrored by `PersonRef` in
 * resources/js/types/people.ts.
 */
final class PersonRefData
{
    private const COLOUR_COUNT = 5;

    /**
     * @return array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}|null
     */
    public static function for(Thread $thread, ?User $user, ?string $fallbackName = null, ?int $userId = null): ?array
    {
        return self::resolver($thread)($user, $fallbackName, $userId);
    }

    /**
     * Loads the thread's participant positions once; the closure then answers
     * for any number of people without further queries. A thread with one person has no colours to give, so the
     * positions are not read for it.
     *
     * @return Closure(?User, ?string=, ?int=): ?array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
     */
    public static function resolver(Thread $thread): Closure
    {
        /** @var array<int, int> $positions */
        $positions = $thread->hasSharedWork() ? ThreadParticipant::query()->where('thread_id', $thread->id)->pluck('position', 'user_id')->map(fn ($position) => (int) $position)->all() : [];

        return function (?User $user, ?string $fallbackName = null, ?int $userId = null) use ($positions): ?array {
            $name = $user === null ? $fallbackName : $user->name;

            if ($name === null || trim($name) === '') {
                return null;
            }

            $position = $user === null ? null : ($positions[$user->id] ?? null);
            $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [$name];

            return [
                'id' => $user === null ? $userId : $user->id,
                'name' => $name,
                'firstName' => $words[0],
                'initials' => $user?->initials() ?? ThreadMessagesData::initials($name),
                'avatarUrl' => $user?->profilePhotoUrl(),
                'colour' => $position === null ? null : (($position - 1) % self::COLOUR_COUNT) + 1,
            ];
        };
    }
}
