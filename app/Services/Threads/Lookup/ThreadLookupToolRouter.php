<?php

namespace App\Services\Threads\Lookup;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Services\Threads\McpToolRouter;
use App\Services\Threads\YakToolRouter;

/**
 * `find_threads` and `read_thread` are tool classes of the catalog (FindThreads, ReadThread); this router, no longer in the chain, runs those two through McpToolRouter and passes every other tool on.
 */
class ThreadLookupToolRouter implements YakToolRouter
{
    public function __construct(private readonly YakToolRouter $inner) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return in_array($call->tool, ['find_threads', 'read_thread'], true)
            ? (new McpToolRouter($this->inner))->handle($thread, $call)
            : $this->inner->handle($thread, $call);
    }
}
