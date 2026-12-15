<?php

namespace App\Mcp;

use App\Enums\ToolSource;
use App\Models\Thread;
use App\Models\User;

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
     * @throws ToolRefused
     */
    public function requirePerson(): User
    {
        return $this->person ?? throw new ToolRefused('No person is behind this turn, so Yak cannot act in anyone\'s name. Ask a person to do this from the thread page.');
    }

    /**
     * @throws ToolRefused
     */
    public function requireThread(string $tool): Thread
    {
        return $this->thread ?? throw new ToolRefused("{$tool} works from inside a Yak thread. Call it from a thread, or ask a person to do this from the thread page.");
    }
}
