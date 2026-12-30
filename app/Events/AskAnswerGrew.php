<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * New text of an answer that Claude is writing, for the person who asked only. The page keeps its text up to `offset`
 * and adds `text`, so an answer that starts again after a tool call comes with offset 0.
 */
class AskAnswerGrew implements ShouldBroadcastNow, ShouldRescue
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(private readonly int $userId, private readonly int $messageId, private readonly int $offset, private readonly string $text, private readonly bool $isAboutReview = false) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->userId}")];
    }

    public function broadcastAs(): string
    {
        return $this->isAboutReview ? 'review-question.grew' : 'ask.grew';
    }

    /**
     * @return array{id: int, offset: int, text: string}
     */
    public function broadcastWith(): array
    {
        return ['id' => $this->messageId, 'offset' => $this->offset, 'text' => $this->text];
    }
}
