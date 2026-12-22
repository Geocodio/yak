<?php

use App\Models\Device;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../Support/AppApiHelpers.php';

/**
 * A call as a connection makes it: a token and no protocol version of the yak command.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, string>  $headers
 */
function telemetryMcpCall(array $headers, string $method, array $params = []): TestResponse
{
    unset($headers['X-Yak-Protocol']);

    return test()->postJson('/api/telemetry/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => (object) $params,
    ], $headers + ['Accept' => 'application/json, text/event-stream']);
}

/**
 * @return array{0: Device, 1: array<string, string>}
 */
function computerWithHeaders(): array
{
    return phoneWithHeaders(isPhone: false);
}

it('lists the telemetry tools for the token of a computer, without monitor', function () {
    [, $headers] = computerWithHeaders();

    $names = collect(telemetryMcpCall($headers, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');

    expect($names)->toContain('trace_summary', 'query_metrics', 'query_logs')->not->toContain('monitor');
});

it('answers a query from the configured store', function () {
    config()->set('telemetry-ui.connections.metrics.url', 'http://telemetryd.test:4319');
    Http::fake(['telemetryd.test:4319/*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => [['metric' => ['route' => '/threads/{thread}'], 'value' => [now()->getTimestamp(), '42']]]]])]);
    [, $headers] = computerWithHeaders();

    $text = telemetryMcpCall($headers, 'tools/call', ['name' => 'query_metrics', 'arguments' => ['query' => 'up']])
        ->assertOk()->json('result.content.0.text');

    expect($text)->toContain('42', 'threads');
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'http://telemetryd.test:4319/api/v1/query'));
});

it('refuses a request without a token', function () {
    telemetryMcpCall([], 'tools/list')->assertUnauthorized();
});

it('refuses a computer that was removed', function () {
    [$device, $headers] = computerWithHeaders();
    $device->update(['revoked_at' => now()]);

    telemetryMcpCall($headers, 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'device_revoked');
});
