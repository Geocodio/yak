<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells open pages that Inertia props backed by outside data changed, so they reload only those props.
 */
class RemoteDataChanged implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    /**
     * @param  string  $channel  A private channel name such as `user.1` or `repository.5`.
     * @param  list<string>  $props
     */
    public function __construct(public readonly string $channel, public readonly array $props) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->channel)];
    }

    public function broadcastAs(): string
    {
        return 'remote.changed';
    }

    /**
     * @return array{props: list<string>}
     */
    public function broadcastWith(): array
    {
        return ['props' => $this->props];
    }
}
