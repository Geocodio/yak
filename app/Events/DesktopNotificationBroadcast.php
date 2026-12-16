<?php

namespace App\Events;

use App\Models\Device;
use App\Support\DesktopChannel;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A guarded push payload for one Mac, with the current needs-you count.
 */
class DesktopNotificationBroadcast implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    /**
     * @param  array{title: string, body: string, url: string, tag: string, event: string, kind: 'thread'|'account', id: ?string}  $payload
     */
    public function __construct(
        public readonly Device $device,
        public readonly array $payload,
        public readonly int $needsYouCount,
    ) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(DesktopChannel::nameFor($this->device))];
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
