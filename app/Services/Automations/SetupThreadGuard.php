<?php

namespace App\Services\Automations;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Connection;
use App\Models\Thread;

/**
 * Refuses the tools that a setup thread may not use: it reads, and its one way to change anything is `propose_automation`.
 * Owner: setup.
 */
class SetupThreadGuard
{
    public function __construct(private readonly ConnectionToolKind $toolKind) {}

    /**
     * @return YakToolResult|null a sentence for the agent when the call is refused
     */
    public function refuse(Thread $thread, YakToolCall $call): ?YakToolResult
    {
        if (! $thread->is_automation_setup) {
            return null;
        }

        if (in_array($call->tool, ['spawn_thread', 'start_thread'], true)) {
            return new YakToolResult(true, "{$call->tool} is not available while you set up an automation. Read, then call propose_automation: a person turns the automation on.");
        }

        if ($call->tool !== 'connection_call') {
            return null;
        }

        $tool = (string) ($call->input['tool'] ?? '');
        $connection = Connection::query()->where('slug', (string) ($call->input['connection'] ?? ''))->first();

        if ($connection === null || $this->toolKind->isRead($connection, $tool)) {
            return null;
        }

        return new YakToolResult(true, "{$tool} changes something in {$connection->name}. A setup run only reads. If the automation needs it, name it in write_tools_wanted with a reason, and a person decides.");
    }
}
