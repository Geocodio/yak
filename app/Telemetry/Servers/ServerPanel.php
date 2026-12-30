<?php

namespace App\Telemetry\Servers;

use App\DataTransferObjects\SandboxReference;
use App\Services\Sandboxes\SandboxServers;
use Cbox\TelemetryUi\Panels\Panel;
use Cbox\TelemetryUi\Queries\Ir\MetricQuery;
use Cbox\TelemetryUi\Queries\Results\DataPoint;
use Cbox\TelemetryUi\Queries\Results\TimeSeries;
use Cbox\TelemetryUi\Support\Format;

/**
 * A chart about sandbox servers. A runner can write any series under any name, so a query asks only
 * for names that `SandboxServers` knows. The queries are raw, so the service picker of the toolbar
 * does not empty them.
 */
abstract class ServerPanel extends Panel
{
    public const string RUNNER_SERVICE = 'yak-runner';

    public static function span(): int
    {
        return 2;
    }

    protected function servers(): SandboxServers
    {
        return app(SandboxServers::class);
    }

    protected static function mainService(): string
    {
        return addcslashes((string) config('telemetry.service.name'), '"\\');
    }

    /** The label matchers of the metrics one server writes about itself. The name must be a known one. */
    protected static function machine(string $server): string
    {
        return $server === SandboxReference::LOCAL
            ? 'service_name="' . self::mainService() . '"'
            : 'service_name="' . self::RUNNER_SERVICE . '",instance="' . $server . '"';
    }

    /** @return list<TimeSeries> */
    protected function read(string $promql): array
    {
        [$start, $end] = $this->range();

        return $this->metrics()->queryRange(MetricQuery::raw($promql), $start, $end);
    }

    /**
     * Chart points with a hole where samples are missing, so no line runs across an outage.
     *
     * @param  list<DataPoint>  $points
     * @return list<array{float, float|null}>
     */
    protected static function line(array $points): array
    {
        $points = array_values(array_filter($points, static fn (DataPoint $point): bool => is_finite($point->value)));
        $steps = [];

        foreach (array_slice($points, 1) as $index => $point) {
            $steps[] = $point->timestamp - $points[$index]->timestamp;
        }

        $step = $steps === [] ? 0.0 : min($steps);
        $data = [];

        foreach ($points as $index => $point) {
            if ($index > 0 && $steps[$index - 1] > 2 * $step) {
                $data[] = [($points[$index - 1]->timestamp + $step) * 1000.0, null];
            }

            $data[] = [$point->timestamp * 1000.0, $point->value];
        }

        return $data;
    }

    /**
     * The newest value of a line, or "No data" for a server that does not answer or whose samples stopped.
     *
     * @param  list<array{float, float|null}>  $line
     */
    protected function now(string $server, array $line, string $unit, bool $perSecond = false): string
    {
        $last = $line === [] ? null : $line[array_key_last($line)][1];

        if ($last === null || $this->stopped($line) || ! $this->servers()->isReachable($server)) {
            return 'No data';
        }

        return match ($unit) {
            'ratio' => Format::percent($last),
            'bytes' => ($last >= 1024 ** 4 ? round($last / 1024 ** 4, 1) . ' TB' : Format::bytes($last)) . ($perSecond ? '/s' : ''),
            default => (string) round($last, 1),
        };
    }

    /**
     * The newest sample is older than two steps and a minute.
     *
     * @param  non-empty-list<array{float, float|null}>  $line
     */
    private function stopped(array $line): bool
    {
        $times = array_column($line, 0);
        $steps = [];

        foreach (array_slice($times, 1) as $index => $time) {
            $steps[] = $time - $times[$index];
        }

        $age = $this->range()[1]->getTimestamp() * 1000.0 - $times[array_key_last($times)];

        return $age > 2 * ($steps === [] ? 0.0 : min($steps)) + 60_000;
    }

    /**
     * `chartCard()` hides a chart of zeros, and zero awake sandboxes is an answer.
     *
     * @param  list<array{name: string, data: list<array{float, float|null}>, color: string}>  $series
     * @param  list<array<string, mixed>>  $stats
     * @return array<string, mixed>
     */
    protected function chart(string $title, string $subtitle, array $series, array $stats, string $unit): array
    {
        $card = $this->chartCard($title, stats: $stats, unit: $unit, span: 2, subtitle: $subtitle, empty: 'No data in this period.');

        if (array_filter(array_column($series, 'data')) !== []) {
            $card['series'] = $series;
        }

        return $card;
    }
}
