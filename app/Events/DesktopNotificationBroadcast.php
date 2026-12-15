<?php

namespace App\Events;

use App\Models\User;
use App\Support\DesktopChannel;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A guarded push payload for the Macs of one person, with the current needs-you count.
 */
class DesktopNotificationBroadcast implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    /**
     * @param  array{title: string, body: string, url: string, tag: string, event: string, kind: 'thread'|'account', id: ?string}  $payload
     */
    public function __construct(
        public readonly User $user,
        public readonly array $payload,
        public readonly int $needsYouCount,
    ) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(DesktopChannel::nameFor($this->user))];
    }

    public function broadcastAs(): string
    {
        return 'desktop.notification';
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string, event: string, kind: 'thread'|'account', id: ?string, needsYouCount: int}
     */
    public function broadcastWith(): array
    {
        return $this->payload + ['needsYouCount' => $this->needsYouCount];
    }
}
