<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells a person's open pages that the Reviews list or its number changed. It has its own name because a listener of
 * `remote.changed` reloads everything it has when an event names none of its props.
 */
class PullRequestsChanged implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    /**
     * @param  list<string>  $props
     */
    public function __construct(public readonly int $userId, public readonly array $props) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->userId}")];
    }

    public function broadcastAs(): string
    {
        return 'pull-requests.changed';
    }

    /**
     * @return array{props: list<string>}
     */
    public function broadcastWith(): array
    {
        return ['props' => $this->props];
    }
}
