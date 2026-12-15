<?php

namespace App\Services\Push;

use App\Models\Thread;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Pusher\Pusher;
use Throwable;

/**
 * Asks Reverb whether a person has the thread open right now. Any failure
 * counts as not viewing: a push is better than silence. A page that has been
 * out of sight for a minute flags itself away and stops counting as viewing
 * while it stays on the channel, so others still see the person.
 */
class ThreadPresence
{
    private const AWAY_TTL_HOURS = 24;

    public function setAway(User $user, Thread $thread, bool $away): void
    {
        $away
            ? Cache::put($this->awayKey($user, $thread), true, now()->addHours(self::AWAY_TTL_HOURS))
            : Cache::forget($this->awayKey($user, $thread));
    }

    public function isViewing(User $user, Thread $thread): bool
    {
        try {
            $pusher = $this->pusher();

            if ($pusher === null) {
                return false;
            }

            $response = $pusher->get("/channels/presence-thread-presence.{$thread->public_id}/users");
            $users = is_array($response) ? ($response['users'] ?? []) : ($response->users ?? []);

            foreach ($users as $member) {
                $id = is_array($member) ? ($member['id'] ?? null) : ($member->id ?? null);

                if ((string) $id === (string) $user->id) {
                    return ! Cache::get($this->awayKey($user, $thread), false);
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private function awayKey(User $user, Thread $thread): string
    {
        return "thread-presence-away:{$thread->id}:{$user->id}";
    }

    protected function pusher(): ?Pusher
    {
        $driver = Broadcast::driver();

        return $driver instanceof PusherBroadcaster ? $driver->getPusher() : null;
    }
}
