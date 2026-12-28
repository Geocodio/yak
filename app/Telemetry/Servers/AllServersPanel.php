<?php

namespace App\Telemetry\Servers;

use App\DataTransferObjects\SandboxReference;
use Cbox\TelemetryUi\Connectors\SourceException;
use Cbox\TelemetryUi\Queries\Results\DataPoint;

/** One line per server, the main server first. A server keeps its color by its place in the list. */
abstract class AllServersPanel extends ServerPanel
{
    private const array COLORS = [1, 2, 5, 3, 4, 6];

    protected string $unit = 'ratio';

    protected bool $perSecond = false;

    abstract protected function title(): string;

    abstract protected function subtitle(): string;

    /**
     * @param  list<string>  $servers
     * @return array<string, list<DataPoint>> server name to samples, without a server that has none
     */
    abstract protected function samples(array $servers): array;

    public function data(): array
    {
        $names = $this->servers()->names();

        try {
            $samples = $this->samples($names);
        } catch (SourceException $exception) {
            return $this->chartCard($this->title(), error: $exception->getMessage(), span: 2, subtitle: $this->subtitle());
        }

        $series = [];
        $stats = [];

        foreach ($names as $index => $name) {
            $label = $name === SandboxReference::LOCAL ? 'Main server' : $name;
            $line = self::line($samples[$name] ?? []);

            $series[] = ['name' => $label, 'data' => $line, 'color' => 'var(--chart-' . self::COLORS[$index % count(self::COLORS)] . ')'];
            $stats[] = $this->stat($label, $this->now($name, $line, $this->unit, $this->perSecond));
        }

        return $this->chart($this->title(), $this->subtitle(), $series, $stats, $this->unit);
    }

    /**
     * The main server and the runners write the same metrics under different labels.
     *
     * @param  list<string>  $servers
     * @param  callable(string): string  $main  matchers to PromQL with one series
     * @param  callable(string): string  $runners  matchers to PromQL with one series per `instance`
     * @return array<string, list<DataPoint>>
     */
    protected function machineSamples(array $servers, callable $main, callable $runners): array
    {
        $samples = [];

        foreach ($this->read($main(self::machine(SandboxReference::LOCAL))) as $series) {
            $samples[SandboxReference::LOCAL] = $series->points;
        }

        $names = array_values(array_diff($servers, [SandboxReference::LOCAL]));

        if ($names === []) {
            return $samples;
        }

        $matchers = 'service_name="' . self::RUNNER_SERVICE . '",instance=~"' . implode('|', $names) . '"';

        // Only known names are drawn, whatever else a runner wrote.
        foreach ($this->read($runners($matchers)) as $series) {
            $samples[$series->labels['instance'] ?? ''] = $series->points;
        }

        return $samples;
    }

    /**
     * A gauge the app writes about every server, with a `server` label.
     *
     * @param  list<string>  $servers
     * @param  callable(string): string  $promql  matchers to PromQL with one series per `server`
     * @return array<string, list<DataPoint>>
     */
    protected function gaugeSamples(array $servers, callable $promql): array
    {
        $samples = [];
        $matchers = 'service_name="' . self::mainService() . '",server=~"' . implode('|', $servers) . '"';

        foreach ($this->read($promql($matchers)) as $series) {
            $samples[$series->labels['server'] ?? ''] = $series->points;
        }

        return $samples;
    }
}
