<?php

namespace App\Events;

use App\Http\Resources\AskMessageData;
use App\Models\AskMessage;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Arr;

/**
 * Tells the person who asked, and nobody else, that a question moved on. It carries no text: a finished answer is read
 * with a request, and a growing one arrives in {@see AskAnswerGrew}.
 */
class AskMessageChanged implements ShouldBroadcastNow, ShouldRescue
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(private readonly AskMessage $message) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->message->user_id}")];
    }

    public function broadcastAs(): string
    {
        return 'ask.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return Arr::only(AskMessageData::from($this->message), ['id', 'state', 'activity', 'failure', 'retryAt']);
    }
}
