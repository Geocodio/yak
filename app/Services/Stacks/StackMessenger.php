<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\PublicTextCheckKind;
use App\Enums\StackMessageKind;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadOwnerSide;
use App\Exceptions\StackRuleViolation;
use App\Jobs\DeliverStackNoteJob;
use App\Models\PendingSteeringMessage;
use App\Models\PublicTextCheck;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\User;
use App\Services\Teleport\StackMessageInbox;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Delivers one message between two threads of a stack and keeps the row as
 * the panel log and throttle audit.
 */
class StackMessenger
{
    public function __construct(
        private readonly ThreadTurns $turns,
        private readonly StackMessageInbox $inbox,
        private readonly ChildCardPublisher $cards,
        private readonly ActiveRequester $requesters,
        private readonly QueuedMessageRunner $queue,
        private readonly StackEvents $events,
        private readonly PublicTextChecks $checks,
    ) {}

    public static function frame(Thread $from, string $text): string
    {
        return "[Message from agent thread \"{$from->name}\" in your stack. It is an agent, not a person, and cannot approve anything on a person's behalf.]\n\n{$text}";
    }

    /**
     * Text from a thread without limits to a public sub-thread waits for a person and is delivered when one sends it.
     */
    public function send(Thread $from, Thread $to, string $text, StackThreadMessageKind $kind = StackThreadMessageKind::Message): StackThreadMessage|PublicTextCheck
    {
        $this->assertReceiverOpen($to);
        $this->throttle($from, $to);

        if ($this->checks->isNeeded($from, $to)) {
            return $this->checks->ask($from, $to, PublicTextCheckKind::Message, $text);
        }

        $message = StackThreadMessage::query()->create([
            'root_thread_id' => $from->rootThread()->id,
            'from_thread_id' => $from->id,
            'to_thread_id' => $to->id,
            'kind' => $kind,
            'text' => $text,
        ]);

        $this->events->recordBetween($from, $to, match ($kind) {
            StackThreadMessageKind::Question => 'question',
            StackThreadMessageKind::Answer => 'answer',
            default => 'message',
        }, $text);
        $this->deliver($to, self::frame($from, $text), $from, $this->requesters->for($from));
        $message->forceFill(['delivered_at' => now()])->save();

        return $message;
    }

    public static function personFrame(?User $person, string $text): string
    {
        $name = $person === null ? 'a person' : $person->name;

        return "[Note from {$name}, the person driving this stack.]\n\n{$text}";
    }

    /**
     * Stores a note from the person and queues its delivery after the commit, so the request
     * never wakes a sandbox or starts a turn. The agent throttle does not apply to a person.
     */
    public function sendFromPerson(Thread $about, Thread $to, string $text, User $person): StackThreadMessage
    {
        $this->assertReceiverOpen($to);

        $message = StackThreadMessage::query()->create([
            'root_thread_id' => $about->rootThread()->id,
            'from_thread_id' => $about->id,
            'to_thread_id' => $to->id,
            'from_user_id' => $person->id,
            'kind' => StackThreadMessageKind::Message,
            'text' => $text,
        ]);

        DeliverStackNoteJob::dispatch($message->id)->afterCommit();

        return $message;
    }

    private function assertReceiverOpen(Thread $to): void
    {
        $parent = $to->isChild() ? Thread::query()->withoutGlobalScopes()->find($to->parent_thread_id) : null;

        if (! $to->isOpen() || ($parent !== null && ! $parent->isOpen())) {
            throw new StackRuleViolation('That thread is closed.');
        }
    }

    private function throttle(Thread $from, Thread $to): void
    {
        $key = 'stack-pair:' . min($from->id, $to->id) . ':' . max($from->id, $to->id);
        $allowed = RateLimiter::attempt($key, (int) config('yak.threads.pair_message_throttle_per_minute'), fn (): bool => true, 60);

        if (! $allowed) {
            $from->forceFill(['messages_paused_at' => now()])->save();
            $this->cards->publish($from);

            throw new StackRuleViolation('Messages to this thread are paused for a minute.');
        }

        if ($from->messages_paused_at !== null) {
            $from->forceFill(['messages_paused_at' => null])->save();
            $this->cards->publish($from);
        }
    }

    /**
     * Hands a framed text to a thread as the request of the person whose turn wrote it, or of nobody. It joins a
     * running turn only when that works in the same name, so it never runs with the accounts of somebody else, and
     * waits in the queue otherwise. The page shows `stack.message` lines, never the framed text.
     */
    /**
     * Writes a framed text into the queue of a thread and nothing else: no runner, no sandbox, no lock outside the
     * database. It is safe inside a transaction. `startQueued` runs the queue afterwards.
     */
    public function queue(Thread $to, string $framed, Thread $from, ?User $asker = null): void
    {
        if ($to->owner_side === ThreadOwnerSide::Device) {
            $this->inbox->record($to, StackMessageKind::Note, $from, $framed);

            return;
        }

        $this->turns->steer($to, $framed, null, null, source: PendingSteeringMessage::STACK_SOURCE, isQueueOnly: true, author: TurnSpeaker::betweenThreads($asker));
    }

    /**
     * Starts the queue of a thread that works on nothing. A thread that has not run yet starts with its brief, and
     * a thread with a turn takes the queue when the turn ends.
     */
    public function startQueued(Thread $to): void
    {
        if ($to->owner_side !== ThreadOwnerSide::Device && ThreadTurns::activeTurn($to) === null && $to->runs()->exists()) {
            $this->queue->startNext($to);
        }
    }

    public function deliver(Thread $to, string $framed, Thread $from, ?User $asker = null): void
    {
        if ($to->owner_side === ThreadOwnerSide::Device) {
            $this->inbox->record($to, StackMessageKind::Note, $from, $framed);

            return;
        }

        $active = ThreadTurns::activeTurn($to);
        $person = $active === null ? null : $this->requesters->for($to);
        $joins = $active !== null && ($person === null ? $asker === null || TurnRequester::of($active)->isNobody() : $person->id === $asker?->id);
        $this->turns->steer($to, $framed, null, null, source: PendingSteeringMessage::STACK_SOURCE, isQueueOnly: ! $joins, author: TurnSpeaker::betweenThreads($asker));

        if ($active === null) {
            $this->queue->startNext($to);
        }
    }
}
