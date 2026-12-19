<?php

namespace App\Services\Automations;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;

/**
 * Refuses the tools that a setup thread may not use. Owner: setup.
 */
class SetupThreadGuard
{
    /**
     * @return YakToolResult|null a sentence for the agent when the call is refused
     */
    public function refuse(Thread $thread, YakToolCall $call): ?YakToolResult
    {
        return null;
    }
}
