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
 * Tells a person's Macs that what needs them has changed, so the menu bar asks for the new number.
 */
class NeedsYouChangedBroadcast implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(public readonly User $user) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(DesktopChannel::nameFor($this->user))];
    }

    public function broadcastAs(): string
    {
        return 'needs-you.changed';
    }

    /**
     * @return array<string, never>
     */
    public function broadcastWith(): array
    {
        return [];
    }
}
