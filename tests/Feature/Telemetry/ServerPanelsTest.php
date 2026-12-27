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
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create());
});

/** @param  array<string, list<array<string, mixed>>>  $results  text the query holds, to the series it answers */
function fakeTelemetryd(array $results = []): void
{
    Http::fake(['telemetryd.test/*' => function (Request $request) use ($results) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $series = collect($results)->first(fn (array $series, string $holds): bool => str_contains($query['query'] ?? '', $holds), []);

        return Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => $series]]);
    }]);
}

/** @param  array<string, string>  $labels */
function telemetrySeries(array $labels, float ...$values): array
{
    $start = now()->getTimestamp() - 15 * (count($values) - 1);

    return ['metric' => $labels, 'values' => array_map(fn (int $index): array => [$start + 15 * $index, (string) $values[$index]], array_keys($values))];
}

/** @param  array<string, string>  $params */
function serverPanel(string $id, array $params = []): TestResponse
{
    return test()->getJson("/telemetry-ui/api/v2/panels/{$id}?" . http_build_query(['service' => 'another-app', ...$params]));
}

/** @return list<string> */
function sentQueries(): array
{
    return Http::recorded()->map(function (array $pair): string {
        parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

        return $query['query'] ?? '';
    })->filter()->values()->all();
}

it('draws one line per server, the main server first, each with its own color', function () {
    reachableServer('runner-1');
    fakeTelemetryd([
        'service_name="yak-main"' => [telemetrySeries([], 0.4, 0.5)],
        'service_name="yak-runner"' => [telemetrySeries(['instance' => 'runner-1'], 0.2), telemetrySeries(['instance' => 'intruder'], 0.9)],
    ]);

    $panel = serverPanel('servers-memory')->assertOk()->json();

    expect(array_column($panel['series'], 'name'))->toBe(['Main server', 'runner-1', 'runner-2'])
        ->and(array_column($panel['series'], 'color'))->toBe(['var(--chart-1)', 'var(--chart-2)', 'var(--chart-5)'])
        ->and($panel['series'][2]['data'])->toBe([])
        ->and(array_column($panel['stats'], 'value', 'label'))->toBe(['Main server' => '50%', 'runner-1' => '20%', 'runner-2' => 'No data'])
        ->and(sentQueries())->toBe([
            'avg(system_memory_utilization_ratio{service_name="yak-main",system_memory_state="used"})',
            'avg by (instance) (system_memory_utilization_ratio{service_name="yak-runner",instance=~"runner-1|runner-2",system_memory_state="used"})',
        ]);
});

it('asks only about the main server when there are no runners', function () {
    config(['yak.sandbox.servers' => '']);
    fakeTelemetryd();

    serverPanel('servers-cpu')->assertOk()->assertJsonPath('series', []);

    expect(sentQueries())->toBe(['avg(system_cpu_utilization_ratio{service_name="yak-main"})']);
});

it('serves every chart of all servers', function (string $id) {
    fakeTelemetryd();

    serverPanel($id)->assertOk()->assertJsonPath('kind', 'chart')->assertJsonPath('error', null);
})->with(['servers-memory', 'servers-cpu', 'servers-disk', 'servers-awake', 'servers-network-in', 'servers-network-out']);

it('keeps a chart of zero awake sandboxes', function () {
    fakeTelemetryd(['yak_server_awake_sandboxes' => [telemetrySeries(['server' => 'local'], 0, 0)]]);

    expect(serverPanel('servers-awake')->json('series.0.data'))->toHaveCount(2)
        ->and(sentQueries()[0])->toContain('service_name="yak-main",server=~"local|runner-1|runner-2"');
});

it('leaves a hole where a server sent nothing', function () {
    $start = now()->getTimestamp() - 600;
    fakeTelemetryd(['service_name="yak-main"' => [['metric' => [], 'values' => [[$start, '1'], [$start + 15, '1'], [$start + 300, '1']]]]]);

    expect(array_column(serverPanel('servers-cpu')->json('series.0.data'), 1))->toBe([1, 1, null, 1]);
});

it('asks for one runner by name', function (string $id, string $holds) {
    fakeTelemetryd();

    serverPanel($id, ['server' => 'runner-1'])->assertOk()->assertJsonPath('error', null);

    expect(sentQueries())->not->toBeEmpty()->each->toContain($holds)->not->toContain('another-app');
})->with([
    ['server-memory', 'service_name="yak-runner",instance="runner-1"'],
    ['server-cpu', 'service_name="yak-runner",instance="runner-1"'],
    ['server-network', 'service_name="yak-runner",instance="runner-1"'],
    ['server-disk', 'service_name="yak-main",server="runner-1"'],
]);

it('asks for the main server by its service', function () {
    fakeTelemetryd();

    serverPanel('server-memory', ['server' => 'local'])->assertOk();

    expect(sentQueries())->not->toBeEmpty()->each->toContain('service_name="yak-main"')->not->toContain('instance=');
});

it('sends nothing for a server it does not know', function (string $id, string $server) {
    fakeTelemetryd();

    serverPanel($id, ['server' => $server])->assertNotFound();

    Http::assertNothingSent();
})->with(['server-memory', 'server-cpu', 'server-disk', 'server-network', 'server-log'])
    ->with(['unknown' => 'runner-9', 'hostile' => 'runner-1",instance=~".*', 'empty' => '']);

it('lists the newest lines of one runner as plain values', function () {
    $nanoseconds = now()->getTimestamp() * 1_000_000_000;
    Http::fake(['telemetryd.test/*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'streams', 'result' => [[
        'stream' => ['service_name' => 'yak-runner', 'detected_level' => 'warn', 'systemd_unit' => 'yak-broker.service'],
        'values' => [[(string) ($nanoseconds - 1_000_000_000), 'older'], [(string) $nanoseconds, '<a href="https://evil.test">click</a>']],
    ]]]])]);

    $rows = serverPanel('server-log', ['server' => 'runner-1'])->assertOk()->json('rows');

    expect($rows[0]['message'])->toBe(['v' => '<a href="https://evil.test">click</a>'])
        ->and($rows[1]['message']['v'])->toBe('older')
        ->and($rows[0]['level'])->toBe(['v' => null, 'badge' => 'Warning', 'tone' => 'warn'])
        ->and($rows[0]['service']['v'])->toBe('Yak')
        ->and(sentQueries()[0])->toBe('{service_name="yak-runner"} | host_name="runner-1"');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'limit=50'));
});

it('names the units in plain words', function () {
    $units = ['incus.service', 'wg-quick@wg-yak.service', 'kernel', 'other.service'];
    Http::fake(['telemetryd.test/*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'streams', 'result' => array_map(fn (string $unit, int $index): array => [
        'stream' => ['systemd_unit' => $unit],
        'values' => [[(string) ((now()->getTimestamp() - $index) * 1_000_000_000), 'line']],
    ], $units, array_keys($units))]])]);

    $rows = serverPanel('server-log', ['server' => 'runner-1'])->assertOk()->json('rows');

    expect(array_column(array_column($rows, 'service'), 'v'))->toBe(['Incus', 'Link', 'Kernel', 'other.service']);
});

it('keeps the lines of runners out of the log of the main server', function () {
    Http::fake(['telemetryd.test/*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'streams', 'result' => []]])]);

    serverPanel('main-server-log', ['log_search' => 'disk'])->assertOk()->assertJsonPath('stream', null);

    expect(sentQueries())->toBe(['{service_name=~".+",service_name!="yak-runner"} |= "disk"']);
});

it('asks for no unscoped machine metric on the host page', function () {
    fakeTelemetryd();

    $panels = test()->getJson('/telemetry-ui/api/v2/pages/host-detail')->assertOk()->json('panels.*.id');

    expect($panels)->toBe(['host-services', 'host-logs']);

    foreach ($panels as $id) {
        serverPanel($id, ['host' => 'main'])->assertOk();
    }

    expect(implode(' ', sentQueries()))->not->toContain('system_');
});

it('reads the old pool gauge for the main server as long as it exists', function (string $id, array $params) {
    fakeTelemetryd();

    serverPanel($id, $params)->assertOk();

    expect(sentQueries()[0])->toContain(' or ')->toContain('yak_sandbox_pool_usage_bytes{service_name="yak-main",state="used"}');
})->with([['servers-disk', []], ['server-disk', ['server' => 'local']]]);

it('does not read the old pool gauge for a runner', function () {
    fakeTelemetryd();

    serverPanel('server-disk', ['server' => 'runner-1'])->assertOk();

    expect(implode(' ', sentQueries()))->not->toContain('yak_sandbox_pool_usage_bytes');
});

it('says No data when the samples of a server that answers stopped', function (int $age, string $value) {
    reachableServer('runner-1');
    $last = now()->getTimestamp() - $age;
    fakeTelemetryd(['service_name="yak-runner"' => [['metric' => [], 'values' => [[$last - 15, '2'], [$last, '2']]]]]);

    expect(serverPanel('server-cpu', ['server' => 'runner-1'])->json('stats.0.value'))->toBe($value);
})->with([[80, '2'], [120, 'No data']]);

it('shows the error of the telemetry server on the card', function (string $id, array $params) {
    Http::fake(['telemetryd.test/*' => Http::response('broken', 500)]);

    $panel = serverPanel($id, $params)->assertOk()->json();

    expect($panel['error'])->not->toBeEmpty();
})->with([['servers-memory', []], ['server-memory', ['server' => 'local']], ['server-log', ['server' => 'runner-1']]]);

it('publishes no pool bytes without a cached pool or without pool values in a reading', function () {
    $telemetry = CboxTelemetry::fake();
    reachableServer('runner-1', ['pool_used' => null, 'pool_total' => null]);

    app(ServerGauges::class)->register();

    $telemetry->assertGaugeNotSet('yak.server.sandbox_pool_usage');
});

it('has no log for the main server', function () {
    fakeTelemetryd();

    serverPanel('server-log', ['server' => 'local'])->assertNotFound();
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
