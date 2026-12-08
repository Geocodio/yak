<?php

namespace App\Http\Resources;

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadAccess;

/**
 * The people the `@` menu offers in a thread: everyone who can see it except the viewer, each as the thread shows
 * them. Mirrored by `MentionPerson` in resources/js/types/thread-comments.ts.
 */
final class ThreadMentionPeopleData
{
    /**
     * @return array{people: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>}
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $resolver = PersonRefData::resolver($thread);
        $people = app(ThreadAccess::class)->peopleWhoCanSee($thread)->whereKeyNot($viewer->id)->orderBy('name')->get();

        $refs = [];

        foreach ($people as $person) {
            $ref = $resolver($person);

            if ($ref !== null) {
                $refs[] = $ref;
            }
        }

        return ['people' => $refs];
    }
}
