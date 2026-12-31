<?php

namespace App\Mcp;

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\ToolSource;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ThreadTurns;

/**
 * Who is behind a tool call: the person of the running turn and the calling thread, or the person of a local device
 * session. There is no fallback to an owner or a last requester.
 */
final readonly class ToolCaller
{
    public function __construct(
        public ?User $person,
        public ?Thread $thread,
        public ToolSource $source,
        public ?string $callId = null,
    ) {}

    /**
     * The source of a message or answer this call writes: the person's own only from their local session. Every other call
     * is Claude's.
     */
    public function messageSource(): string
    {
        return $this->source === ToolSource::Device ? ThreadMessageInput::FROM_PERSON : PendingSteeringMessage::AGENT_SOURCE;
    }

    /**
     * @throws ToolRefused
     */
    public function requirePerson(): User
    {
        return $this->person ?? throw new ToolRefused('No person is behind this turn, so Yak cannot act in anyone\'s name. Ask a person to do this from the thread page.');
    }

    /**
     * The calling turn works on words that the person of the turn wrote: not on a report of a sub-thread, an automation,
     * or the request that another thread wrote.
     *
     * @throws ToolRefused
     */
    public function requirePersonsWords(string $refusal): void
    {
        $person = $this->requirePerson();
        $turn = $this->thread === null ? null : ThreadTurns::activeTurn($this->thread);

        if ($turn === null || ! ThreadTurnMessage::query()->where('task_run_id', $turn->id)->where('author_user_id', $person->id)->whereIn('source', ['thread', ...TurnSpeaker::OUTSIDE_SOURCES])->exists()) {
            throw new ToolRefused($refusal);
        }
    }

    /**
     * @throws ToolRefused
     */
    public function requireThread(string $tool): Thread
    {
        return $this->thread ?? throw new ToolRefused("{$tool} works from inside a Yak thread. Call it from a thread, or ask a person to do this from the thread page.");
    }
}
