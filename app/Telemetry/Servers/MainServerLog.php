<?php

namespace App\Telemetry\Servers;

use Cbox\TelemetryUi\Panels\Builtin\LogViewer;
use Cbox\TelemetryUi\Queries\Ir\LabelMatcher;
use Cbox\TelemetryUi\Queries\Ir\LogQuery;
use Cbox\TelemetryUi\Queries\Ir\MatchOp;
use Cbox\TelemetryUi\Support\ScopeLabels;

/**
 * The log lines of the main server. A runner's lines never show under its name, and never become a
 * trace link there. The service picker of the toolbar does not apply.
 */
final class MainServerLog extends LogViewer
{
    protected function narrow(LogQuery $query): LogQuery
    {
        $service = ScopeLabels::logs('service');

        return LogQuery::stream(
            new LabelMatcher($service, MatchOp::Re, '.+'),
            new LabelMatcher($service, MatchOp::Neq, ServerPanel::RUNNER_SERVICE),
        );
    }

    protected function logsFollowFleet(): bool
    {
        return false;
    }

    protected function title(): string
    {
        return 'Machine logs';
    }

    /** The live tail knows only the shared filters, so it would show the runners. */
    protected function tails(): bool
    {
        return false;
    }
}
