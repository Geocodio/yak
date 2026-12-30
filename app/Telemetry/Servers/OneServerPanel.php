<?php

namespace App\Telemetry\Servers;

use Cbox\TelemetryUi\Connectors\SourceException;
use Cbox\TelemetryUi\Panels\Attributes\Param;

/** The chart of one server, named by the `server` parameter. An unknown name answers 404. */
abstract class OneServerPanel extends ServerPanel
{
    #[Param('server')]
    public string $server = '';

    protected string $unit = 'bytes';

    protected bool $perSecond = false;

    abstract protected function title(): string;

    abstract protected function subtitle(): string;

    /** @return array<string, string> line name to PromQL with one series */
    abstract protected function queries(): array;

    protected function boot(): void
    {
        abort_unless(in_array($this->server, $this->servers()->names(), true), 404);
    }

    public function data(): array
    {
        $series = [];
        $stats = [];

        try {
            foreach ($this->queries() as $name => $promql) {
                $line = self::line(($this->read($promql)[0] ?? null)->points ?? []);

                $series[] = ['name' => $name, 'data' => $line, 'color' => 'var(--chart-' . (count($series) + 1) . ')'];
                $stats[] = $this->stat($name, $this->now($this->server, $line, $this->unit, $this->perSecond));
            }
        } catch (SourceException $exception) {
            return $this->chartCard($this->title(), error: $exception->getMessage(), span: 2, subtitle: $this->subtitle());
        }

        return $this->chart($this->title(), $this->subtitle(), $series, $stats, $this->unit);
    }
}
