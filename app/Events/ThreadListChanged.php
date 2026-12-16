<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells one person's open sidebars that a thread's state for them changed, so they reload the list.
 */
class ThreadListChanged implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(public readonly int $userId, public readonly string $threadId, public readonly ?string $state) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->userId}")];
    }

    public function broadcastAs(): string
    {
        return 'thread-list.changed';
    }

    /**
     * @return array{threadId: string, state: string|null}
     */
    public function broadcastWith(): array
    {
        return ['threadId' => $this->threadId, 'state' => $this->state];
    }
}
