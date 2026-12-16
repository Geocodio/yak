<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use LogicException;

/**
 * A tool that only a thread's own router chain answers: McpToolRouter passes it on, so run() is never reached.
 */
abstract class ThreadOnlyTool extends YakTool
{
    public function threadOnly(): bool
    {
        return true;
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        throw new LogicException('handled by the thread router chain');
    }
}
