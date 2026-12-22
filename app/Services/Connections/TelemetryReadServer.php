<?php

namespace App\Services\Connections;

use Cbox\TelemetryUi\Mcp\Servers\TelemetryServer;
use Cbox\TelemetryUi\Mcp\Tools\CompareTracesTool;
use Cbox\TelemetryUi\Mcp\Tools\ListMonitorsTool;
use Cbox\TelemetryUi\Mcp\Tools\ListServicesTool;
use Cbox\TelemetryUi\Mcp\Tools\ListTracesTool;
use Cbox\TelemetryUi\Mcp\Tools\QueryLogsTool;
use Cbox\TelemetryUi\Mcp\Tools\QueryMetricsTool;
use Cbox\TelemetryUi\Mcp\Tools\QueryRangeTool;
use Cbox\TelemetryUi\Mcp\Tools\SearchTracesTool;
use Cbox\TelemetryUi\Mcp\Tools\TraceContextTool;
use Cbox\TelemetryUi\Mcp\Tools\TraceMarkdownTool;
use Cbox\TelemetryUi\Mcp\Tools\TraceSummaryTool;
use Laravel\Mcp\Server\Tool;

/**
 * The package's server with the tools that read, named here: the package marks only one of them as read-only. A tool
 * that writes, or that another package adds, is not on it.
 */
class TelemetryReadServer extends TelemetryServer
{
    /**
     * @var array<int, class-string<Tool>>
     */
    protected array $tools = [
        ListServicesTool::class,
        QueryMetricsTool::class,
        QueryRangeTool::class,
        SearchTracesTool::class,
        QueryLogsTool::class,
        TraceContextTool::class,
        ListTracesTool::class,
        TraceSummaryTool::class,
        TraceMarkdownTool::class,
        CompareTracesTool::class,
        ListMonitorsTool::class,
    ];

    /**
     * The parent adds the write tool when the config asks for it, so it is not called.
     */
    protected function boot(): void {}
}
