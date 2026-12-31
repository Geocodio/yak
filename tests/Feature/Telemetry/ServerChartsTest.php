<?php

use App\Models\Thread;
use App\Models\User;
use App\Telemetry\Servers\ServerGauges;
use Cbox\Telemetry\Facades\Telemetry as CboxTelemetry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config([
        'yak.sandbox.servers' => 'runner-1,runner-2',
        'telemetry.service.name' => 'yak-main',
        'telemetry-ui.connections.metrics.url' => 'http://telemetryd.test',
        'telemetry-ui.connections.logs.url' => 'http://telemetryd.test',
    ]);
    // Fakes the readings in Redis. No test server has this name, so every runner starts out silent.
    reachableServer('no-server');
    Process::fake();
    $this->actingAs(User::factory()->create());
});

/** @param  array<string, list<array<string, mixed>>>  $results  text the query holds, to the series it answers */
function chartSource(array $results = []): void
{
    Http::fake(['telemetryd.test/*' => function (Request $request) use ($results) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $series = collect($results)->first(fn (array $series, string $holds): bool => str_contains($query['query'] ?? '', $holds), []);

        return Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => $series]]);
    }]);
}

/**
 * Samples 15 seconds apart, the last one `$age` seconds old.
 *
 * @param  array<string, string>  $labels
 * @param  list<float|int|string>  $values
 * @return array<string, mixed>
 */
function chartSeries(array $values, array $labels = [], int $age = 0): array
{
    $start = now()->getTimestamp() - $age - 15 * (count($values) - 1);

    return ['metric' => $labels, 'values' => array_map(fn (int $index): array => [$start + 15 * $index, (string) $values[$index]], array_keys($values))];
}

/**
 * The charts read the real clock for their period, so the period is given.
 *
 * @param  array<string, string>  $params
 */
function chartPanel(string $id, array $params = []): TestResponse
{
    return test()->getJson("/telemetry-ui/api/v2/panels/{$id}?" . http_build_query(['service' => 'another-app', 'from' => now()->subHour()->getTimestamp(), 'to' => now()->getTimestamp(), ...$params]));
}

/** @return list<string> the queries sent since the last call */
function chartQueries(): array
{
    $seen = app()->bound('charts.queries-seen') ? app('charts.queries-seen') : 0;
    $new = Http::recorded()->slice($seen);
    app()->instance('charts.queries-seen', $seen + $new->count());

    return $new->map(function (array $pair): string {
        parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

        return $query['query'] ?? '';
    })->filter()->values()->all();
}

it('draws one line for each server, the main server first, each with its own color', function () {
    reachableServer('runner-1');
    chartSource([
        'service_name="yak-main"' => [chartSeries([0.4, 0.5])],
        'service_name="yak-runner"' => [chartSeries([0.2], ['instance' => 'runner-1']), chartSeries([0.9], ['instance' => 'intruder'])],
    ]);

    $panel = chartPanel('servers-memory')->assertOk()->json();

    expect(array_column($panel['series'], 'name'))->toBe(['Main server', 'runner-1', 'runner-2'])
        ->and(array_column($panel['series'], 'color'))->toBe(['var(--chart-1)', 'var(--chart-2)', 'var(--chart-5)'])
        ->and($panel['series'][2]['data'])->toBe([])
        ->and(array_column($panel['stats'], 'value', 'label'))->toBe(['Main server' => '50%', 'runner-1' => '20%', 'runner-2' => 'No data'])
        ->and(chartQueries())->toBe([
            'avg(system_memory_utilization_ratio{service_name="yak-main",system_memory_state="used"})',
            'avg by (instance) (system_memory_utilization_ratio{service_name="yak-runner",instance=~"runner-1|runner-2",system_memory_state="used"})',
        ]);
});

it('asks each chart of all servers for the metric of both kinds of server', function () {
    chartSource();
    $runners = 'service_name="yak-runner",instance=~"runner-1|runner-2"';
    $main = 'service_name="yak-main"';
    $gauge = 'service_name="yak-main",server=~"local|runner-1|runner-2"';
    $queries = [];

    foreach (['servers-cpu', 'servers-network-in', 'servers-network-out', 'servers-awake', 'servers-disk'] as $id) {
        chartPanel($id)->assertOk()->assertJsonPath('kind', 'chart')->assertJsonPath('error', null)->assertJsonPath('series', []);
        $queries[$id] = chartQueries();
    }

    expect($queries['servers-cpu'])->toBe(["avg(system_cpu_utilization_ratio{{$main}})", "1 - avg by (instance) (system_cpu_utilization_ratio{{$runners},system_cpu_state=\"idle\"})"])
        ->and($queries['servers-network-in'][0])->toStartWith("sum(rate(system_network_io_bytes_total{{$main},network_io_direction=\"receive\"}[")
        ->and($queries['servers-network-in'][1])->toStartWith("sum by (instance) (rate(system_network_io_bytes_total{{$runners},network_io_direction=\"receive\"}[")
        ->and($queries['servers-network-out'][0])->toStartWith("sum(rate(system_network_io_bytes_total{{$main},network_io_direction=\"transmit\"}[")
        ->and($queries['servers-network-out'][1])->toStartWith("sum by (instance) (rate(system_network_io_bytes_total{{$runners},network_io_direction=\"transmit\"}[")
        ->and($queries['servers-awake'])->toBe(["max by (server) (yak_server_awake_sandboxes{{$gauge}})"])
        ->and($queries['servers-disk'])->toBe(["max by (server) (yak_server_sandbox_pool_usage_bytes{{$gauge},state=\"used\"}) / max by (server) (yak_server_sandbox_pool_usage_bytes{{$gauge},state=\"total\"}) or label_replace(max(yak_sandbox_pool_usage_bytes{{$main},state=\"used\"}) / max(yak_sandbox_pool_usage_bytes{{$main},state=\"total\"}), \"server\", \"local\", \"\", \"\")"]);
});

it('asks only about the main server when there are no runners', function () {
    config(['yak.sandbox.servers' => '']);
    chartSource();

    chartPanel('servers-cpu')->assertOk()->assertJsonPath('series', []);

    expect(chartQueries())->toBe(['avg(system_cpu_utilization_ratio{service_name="yak-main"})']);
});

it('keeps a chart of zero awake sandboxes', function () {
    reachableServer('runner-1');
    chartSource(['yak_server_awake_sandboxes' => [chartSeries([0, 0], ['server' => 'runner-1'])]]);

    $panel = chartPanel('servers-awake')->json();

    expect($panel['series'][1]['data'])->toHaveCount(2)
        ->and($panel['stats'][1]['value'])->toBe('0');
});

it('leaves a hole where a server sent nothing', function () {
    $start = now()->getTimestamp() - 600;
    chartSource(['service_name="yak-main"' => [['metric' => [], 'values' => [[$start, '1'], [$start + 15, 'NaN'], [$start + 15, '1'], [$start + 45, '1'], [$start + 300, '1']]]]]);

    $data = chartPanel('servers-cpu')->json('series.0.data');

    expect(array_column($data, 1))->toBe([1, 1, 1, null, 1])
        ->and($data[3][0])->toEqual(($start + 60) * 1000);
});

it('writes the newest value in the unit of the chart, and No data once the samples stopped', function (string $id, float|int $value, string $shown, int $age = 0) {
    reachableServer('runner-1');
    chartSource(['service_name="yak-runner"' => [chartSeries([$value, $value], age: $age)]]);

    expect(chartPanel($id, ['server' => 'runner-1'])->json('stats.0.value'))->toBe($shown);
})->with([
    'load' => ['server-cpu', 2.34, '2.3'],
    'terabytes' => ['server-memory', 1.5 * 1024 ** 4, '1.5 TB'],
    'terabytes a second' => ['server-network', 2 * 1024 ** 4, '2 TB/s'],
    'samples still coming' => ['server-cpu', 2, '2', 80],
    'samples stopped' => ['server-cpu', 2, 'No data', 120],
]);

it('asks for the metrics of one server by its name', function () {
    chartSource();
    $runner = 'service_name="yak-runner",instance="runner-1"';
    $queries = [];

    foreach (['server-memory', 'server-cpu', 'server-network', 'server-disk'] as $id) {
        chartPanel($id, ['server' => 'runner-1'])->assertOk()->assertJsonPath('error', null);
        $queries[$id] = chartQueries();
    }
    chartPanel('server-memory', ['server' => 'local'])->assertOk();
    $main = chartQueries();
    chartPanel('server-disk', ['server' => 'local'])->assertOk();
    $mainDisk = chartQueries();

    $used = "avg(system_memory_usage_bytes{{$runner},system_memory_state=\"used\"})";
    expect($queries['server-memory'])->toBe([$used, "{$used} / avg(system_memory_utilization_ratio{{$runner},system_memory_state=\"used\"})"])
        ->and($queries['server-cpu'])->toBe(["avg(system_cpu_load_average_1m{{$runner}})", "avg(system_cpu_load_average_5m{{$runner}})", "avg(system_cpu_load_average_15m{{$runner}})"])
        ->and($queries['server-network'])->toHaveCount(2)
        ->and($queries['server-network'][0])->toStartWith("sum(rate(system_network_io_bytes_total{{$runner},network_io_direction=\"receive\"}[")
        ->and($queries['server-network'][1])->toStartWith("sum(rate(system_network_io_bytes_total{{$runner},network_io_direction=\"transmit\"}[")
        ->and($queries['server-disk'])->toBe([
            'max(yak_server_sandbox_pool_usage_bytes{service_name="yak-main",server="runner-1",state="used"})',
            'max(yak_server_sandbox_pool_usage_bytes{service_name="yak-main",server="runner-1",state="total"})',
        ])
        ->and($main[0])->toBe('avg(system_memory_usage_bytes{service_name="yak-main",system_memory_state="used"})')
        ->and($mainDisk[0])->toBe('max(yak_server_sandbox_pool_usage_bytes{service_name="yak-main",server="local",state="used"}) or max(yak_sandbox_pool_usage_bytes{service_name="yak-main",state="used"})');
});

it('names the lines of one server and says how many threads it has', function () {
    reachableServer('runner-1');
    chartSource(['load_average' => [chartSeries([1, 1])]]);

    $panel = chartPanel('server-cpu', ['server' => 'runner-1'])->json();

    expect(array_column($panel['series'], 'name'))->toBe(['1m', '5m', '15m'])
        ->and(array_column($panel['series'], 'color'))->toBe(['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)'])
        ->and($panel['subtitle'])->toBe('Processes that run or wait. This server has 8 threads.')
        ->and(chartPanel('server-cpu', ['server' => 'runner-2'])->json('subtitle'))->toBe('Processes that run or wait.');
});

it('sends nothing for a server it does not know', function () {
    chartSource();
    $hostile = 'runner-1",instance=~".*';

    foreach (['server-memory', 'server-cpu', 'server-disk', 'server-network', 'server-log'] as $id) {
        foreach (['runner-9', $hostile, ''] as $server) {
            chartPanel($id, ['server' => $server])->assertNotFound();
        }
    }
    chartPanel('server-log', ['server' => 'local'])->assertNotFound();

    Http::assertNothingSent();
});

it('lists the newest lines of one runner as plain, short values', function () {
    $second = 1_000_000_000;
    $now = now()->getTimestamp() * $second;
    $lines = [
        ['warn', 'yak-broker.service', $now - $second, '<a href="https://evil.test">click</a>'],
        ['error', 'incus.service', $now - 2 * $second, str_repeat('x', 600)],
        ['debug', 'wg-quick@wg-yak.service', $now - 3 * $second, 'link'],
        ['', 'kernel', $now - 4 * $second, 'boot'],
        ['info', str_repeat('u', 70), $now - 5 * $second, 'other'],
    ];
    Http::fake(['telemetryd.test/*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'streams', 'result' => array_map(fn (array $line): array => [
        'stream' => ['service_name' => 'yak-runner', 'detected_level' => $line[0], 'systemd_unit' => $line[1]],
        'values' => [[(string) $line[2], $line[3]]],
    ], array_reverse($lines))]])]);

    $rows = chartPanel('server-log', ['server' => 'runner-1'])->assertOk()->json('rows');

    expect($rows[0]['message'])->toBe(['v' => '<a href="https://evil.test">click</a>'])
        ->and($rows[1]['message']['v'])->toBe(str_repeat('x', 500) . '...')
        ->and(array_column(array_column($rows, 'level'), 'badge'))->toBe(['Warning', 'Error', 'Debug', 'Info', 'Info'])
        ->and(array_column(array_column($rows, 'level'), 'tone'))->toBe(['warn', 'danger', 'dim', 'info', 'info'])
        ->and(array_column(array_column($rows, 'service'), 'v'))->toBe(['Yak', 'Incus', 'Link', 'Kernel', str_repeat('u', 60) . '...'])
        ->and(chartQueries())->toBe(['{service_name="yak-runner"} | host_name="runner-1"']);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'limit=50'));
});

it('keeps the lines of runners out of the log of the main server', function () {
    Http::fake(['telemetryd.test/*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'streams', 'result' => []]])]);

    chartPanel('main-server-log', ['log_search' => 'disk'])->assertOk()->assertJsonPath('stream', null)->assertJsonPath('title', 'Machine logs');

    expect(chartQueries())->toBe(['{service_name=~".+",service_name!="yak-runner"} |= "disk"']);
});

it('asks for no unscoped machine metric on the host page', function () {
    chartSource();

    $panels = $this->getJson('/telemetry-ui/api/v2/pages/host-detail')->assertOk()->json('panels.*.id');
    foreach ($panels as $id) {
        chartPanel($id, ['host' => 'main'])->assertOk();
    }

    expect($panels)->toBe(['host-services', 'host-logs'])
        ->and(implode(' ', chartQueries()))->not->toContain('system_');
});

it('shows the error of the telemetry server on the card', function () {
    Http::fake(['telemetryd.test/*' => Http::response('broken', 500)]);

    foreach ([['servers-memory', []], ['server-memory', ['server' => 'local']], ['server-log', ['server' => 'runner-1']]] as [$id, $params]) {
        expect(chartPanel($id, $params)->assertOk()->json('error'))->not->toBeEmpty();
    }
});

it('publishes awake sandboxes and pool bytes only for servers it has a reading of', function () {
    $telemetry = CboxTelemetry::fake();
    Cache::put('yak:sandbox-pool:main', ['usedBytes' => 10, 'totalBytes' => 100]);
    reachableServer('runner-1', ['pool_used' => 20, 'pool_total' => 200]);
    Thread::factory()->paused()->create();

    app(ServerGauges::class)->register();

    expect($telemetry->metricLabelValues('yak.server.awake_sandboxes', 'server'))->toEqualCanonicalizing(['local', 'runner-1'])
        ->and($telemetry->metricLabelValues('yak.server.sandbox_pool_usage', 'server'))->toEqualCanonicalizing(['local', 'runner-1'])
        ->and($telemetry->gaugeValue('yak.server.awake_sandboxes', ['server' => 'local']))->toBe(1.0)
        ->and($telemetry->gaugeValue('yak.server.sandbox_pool_usage', ['server' => 'local', 'state' => 'used']))->toBe(10.0)
        ->and($telemetry->gaugeValue('yak.server.sandbox_pool_usage', ['server' => 'runner-1', 'state' => 'total']))->toBe(200.0);
    Process::assertNothingRan();
});

it('publishes no pool bytes without a cached pool or without pool values in a reading', function () {
    $telemetry = CboxTelemetry::fake();
    reachableServer('runner-1', ['pool_used' => null, 'pool_total' => null]);
    reachableServer('runner-2', ['pool_used' => 0, 'pool_total' => 0]);

    app(ServerGauges::class)->register();

    $telemetry->assertGaugeNotSet('yak.server.sandbox_pool_usage');
});
