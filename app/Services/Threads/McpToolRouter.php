<?php

namespace App\Services\Threads;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ToolSource;
use App\Mcp\ToolCaller;
use App\Mcp\ToolPending;
use App\Mcp\Tools\ThreadOnlyTool;
use App\Mcp\YakToolCatalog;
use App\Models\Thread;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Runs the tool classes of the catalog for a thread's runner, in the name of the person of the running turn. A
 * {@see ThreadOnlyTool}, which has no code of its own, a tool hidden in the thread and an unknown tool go to the router
 * it wraps.
 */
class McpToolRouter implements YakToolRouter
{
    public function __construct(private readonly YakToolRouter $inner) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        $tool = YakToolCatalog::find($call->tool);

        if ($tool === null || $tool instanceof ThreadOnlyTool || $tool->hiddenIn($thread)) {
            return $this->inner->handle($thread, $call);
        }

        app()->instance(ToolCaller::class, new ToolCaller(app(ActiveRequester::class)->forTool($thread), $thread, ToolSource::Thread, $call->callId));

        try {
            $response = app()->call([$tool, 'handle'], ['request' => new Request($call->input)]);
        } catch (ToolPending) {
            return YakToolResult::pending();
        } finally {
            app()->forgetInstance(ToolCaller::class);
        }

        return $this->result($response);
    }

    private function result(Response $response): YakToolResult
    {
        return new YakToolResult($response->isError(), (string) $response->content());
    }
}
