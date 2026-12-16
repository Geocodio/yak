<?php

namespace App\Http\Middleware;

use App\Enums\ToolSource;
use App\Mcp\ToolCaller;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the person behind the device token as the tool caller, before the MCP server lists or calls a tool.
 */
class BindDeviceToolCaller
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->instance(ToolCaller::class, new ToolCaller($request->user(), null, ToolSource::Device));

        return $next($request);
    }
}
