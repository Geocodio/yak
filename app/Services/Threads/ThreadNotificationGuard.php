<?php

namespace App\Services\Threads;

use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;

/**
 * Every notification about a thread asks here first, so it only reaches people
 * who can see the thread. They get the title and the message, also of a private
 * thread. Only the push and email of a private thread that read a sensitive
 * connection stay generic.
 */
class ThreadNotificationGuard
{
    public function __construct(private readonly ThreadAccess $access, private readonly ConnectionSensitivity $sensitivity) {}

    public function mayNotify(User $user, Thread $thread): bool
    {
        return $this->access->canSee($user, $thread);
    }

    /**
     * Whether a push or an email leaves out the title and the message, because they can hold text from a sensitive connection.
     */
    public function hidesContent(Thread $thread): bool
    {
        return $thread->isPrivate() && $this->sensitivity->sensitiveUsesOf($thread)->isNotEmpty();
    }

    /**
     * The title of a Live Activity, which goes through Apple.
     */
    public function liveActivityTitle(Thread $thread): string
    {
        return $this->hidesContent($thread) ? 'Private thread' : $thread->title;
    }

    /**
     * What a push may carry.
     *
     * @return array{title: string, body: string}
     */
    public function pushPayload(Thread $thread, string $body): array
    {
        if ($this->hidesContent($thread)) {
            return ['title' => 'Private thread', 'body' => 'Open Yak to read it.'];
        }

        return ['title' => $thread->title, 'body' => $body];
    }

    /**
     * @param  iterable<User>  $users
     * @return list<User>
     */
    public function recipientsFor(Thread $thread, iterable $users): array
    {
        $recipients = [];

        foreach ($users as $user) {
            if ($this->mayNotify($user, $thread)) {
                $recipients[] = $user;
            }
        }

        return $recipients;
    }
}
