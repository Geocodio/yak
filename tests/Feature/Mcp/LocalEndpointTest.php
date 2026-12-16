<?php

use App\Models\Thread;
use App\Models\User;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../Teleport/CliTestHelpers.php';

function localMcpCall(string $token, string $method, array $params = [], array $headers = []): TestResponse
{
    return test()->postJson('/api/cli/v1/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => (object) $params,
    ], $headers + cliHeaders($token) + ['Accept' => 'application/json, text/event-stream']);
}

it('lists only tools that work without a thread', function () {
    [, $token] = makeDevice();

    $names = collect(localMcpCall($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');

    expect($names)->toContain('find_threads', 'read_thread')->not->toContain('propose_plan');
});

it('refuses a request without a device token', function () {
    $this->postJson('/api/cli/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['X-Yak-Protocol' => '1'])
        ->assertUnauthorized();
});

it('refuses an invalid device token', function () {
    localMcpCall('yakdev_unknown', 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
});

it('refuses an old protocol', function () {
    [, $token] = makeDevice();

    localMcpCall($token, 'tools/list', [], ['X-Yak-Protocol' => '0'])->assertStatus(426)->assertJsonPath('error', 'protocol_too_old');
});

it('finds a thread the device user can see', function () {
    [$device, $token] = makeDevice();
    $thread = Thread::factory()->ownedByDevice($device->id)->create(['title' => 'fix-login-bug']);

    $text = localMcpCall($token, 'tools/call', ['name' => 'find_threads', 'arguments' => ['query' => 'login']])
        ->assertOk()->json('result.content.0.text');

    expect($text)->toContain($thread->public_id);
});

it('does not show a private thread of another person', function () {
    [, $token] = makeDevice();
    $other = Thread::factory()->private(User::factory()->create())->create(['title' => 'fix-login-bug']);

    $text = localMcpCall($token, 'tools/call', ['name' => 'find_threads', 'arguments' => ['query' => 'login']])
        ->assertOk()->json('result.content.0.text');

    expect($text)->not->toContain($other->public_id);
});

it('refuses a thread-only tool called by name', function () {
    [, $token] = makeDevice();

    localMcpCall($token, 'tools/call', ['name' => 'propose_plan', 'arguments' => []])->assertJsonPath('error.code', -32602);
});

it('does not list list_threads to a device, which has no thread to list', function () {
    [, $token] = makeDevice();

    $names = collect(localMcpCall($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');

    expect($names)->not->toContain('list_threads');
});
