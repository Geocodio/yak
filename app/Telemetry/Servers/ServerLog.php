<?php

namespace App\Telemetry\Servers;

use App\DataTransferObjects\SandboxReference;
use Cbox\TelemetryUi\Connectors\SourceException;
use Cbox\TelemetryUi\Panels\Attributes\Param;
use Cbox\TelemetryUi\Panels\Ui;
use Cbox\TelemetryUi\Queries\Ir\LabelMatcher;
use Cbox\TelemetryUi\Queries\Ir\LogQuery;
use Cbox\TelemetryUi\Queries\Ir\MatchOp;
use Cbox\TelemetryUi\Queries\Results\LogEntry;
use Cbox\TelemetryUi\Support\DisplayTime;
use Cbox\TelemetryUi\Support\ScopeLabels;
use Illuminate\Support\Str;

/**
 * The newest lines a runner sent. The text comes from a less trusted machine, so it is only ever a
 * table value: no link, no markup, and a cut length.
 */
final class ServerLog extends ServerPanel
{
    private const int LINES = 50;

    #[Param('server')]
    public string $server = '';

    protected function boot(): void
    {
        abort_unless($this->server !== SandboxReference::LOCAL && in_array($this->server, $this->servers()->names(), true), 404);
    }

    public function data(): array
    {
        [$start, $end] = $this->range();
        $query = LogQuery::stream(new LabelMatcher(ScopeLabels::logs('service'), MatchOp::Eq, self::RUNNER_SERVICE))
            ->whereLabel(ScopeLabels::logs('host'), MatchOp::Eq, $this->server);
        $rows = [];
        $error = null;

        try {
            $entries = $this->logs()->query($query, $start, $end, limit: self::LINES);
            usort($entries, static fn (LogEntry $one, LogEntry $other): int => $other->timestampNano <=> $one->timestampNano);
            $rows = array_map($this->row(...), array_slice($entries, 0, self::LINES));
        } catch (SourceException $exception) {
            $error = $exception->getMessage();
        }

        return Ui::table('What this server reported', [
            Ui::col('time', 'Time', width: '90px'),
            Ui::col('level', 'Level', width: '90px'),
            Ui::col('service', 'Service', width: '90px'),
            Ui::col('message', 'Message'),
        ], $rows, [
            'subtitle' => 'The newest ' . self::LINES . ' lines of the services Yak uses on this server',
            'span' => 2,
            'error' => $error,
            'empty' => 'No lines in this period.',
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    private function row(LogEntry $entry): array
    {
        [$level, $tone] = match (strtolower($entry->labels['detected_level'] ?? $entry->labels['level'] ?? '')) {
            'fatal', 'critical', 'error' => ['Error', 'danger'],
            'warn', 'warning' => ['Warning', 'warn'],
            'debug', 'trace' => ['Debug', 'dim'],
            default => ['Info', 'info'],
        };

        return [
            'time' => Ui::cell(DisplayTime::at($entry->timestamp(), 'H:i:s'), ['mono' => true]),
            'level' => Ui::cell(null, ['badge' => $level, 'tone' => $tone]),
            'service' => Ui::cell(self::service($entry->labels['systemd_unit'] ?? '')),
            'message' => Ui::cell(Str::limit($entry->line, 500)),
        ];
    }

    private static function service(string $unit): string
    {
        return match (true) {
            $unit === 'yak-broker.service' => 'Yak',
            $unit === 'incus.service' => 'Incus',
            str_starts_with($unit, 'wg-quick@') => 'Link',
            $unit === 'kernel' => 'Kernel',
            default => Str::limit($unit, 60),
        };
    }
}
