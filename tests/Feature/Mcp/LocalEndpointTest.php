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

/** @return list<string> every tool the device is offered, over all pages of the list */
function localMcpToolNames(string $token): array
{
    $names = [];
    $cursor = null;

    do {
        $result = localMcpCall($token, 'tools/list', $cursor === null ? [] : ['cursor' => $cursor])->assertOk()->json('result');
        $names = [...$names, ...array_column($result['tools'], 'name')];
        $cursor = $result['nextCursor'] ?? null;
    } while ($cursor !== null);

    return $names;
}

it('refuses a request without a valid device token or with an old protocol', function () {
    $this->postJson('/api/cli/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['X-Yak-Protocol' => '1'])
        ->assertUnauthorized();

    localMcpCall('yakdev_unknown', 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_token');

    [, $token] = makeDevice();

    localMcpCall($token, 'tools/list', [], ['X-Yak-Protocol' => '0'])->assertStatus(426)->assertJsonPath('error', 'protocol_too_old');
});

it('gives a device only the tools that work without a thread, over the threads its person may see', function () {
    [$device, $token] = makeDevice();
    $own = Thread::factory()->ownedByDevice($device->id)->create(['title' => 'fix-login-bug']);
    $other = Thread::factory()->private(User::factory()->create())->create(['title' => 'fix-login-bug']);

    $names = localMcpToolNames($token);

    expect($names)->toContain('find_threads', 'read_thread')->not->toContain('propose_plan')->not->toContain('list_threads')
        ->not->toContain('review_items')->not->toContain('mark_review_item')->not->toContain('request_follow_up_review');

    $text = localMcpCall($token, 'tools/call', ['name' => 'find_threads', 'arguments' => ['query' => 'login']])
        ->assertOk()->json('result.content.0.text');

    expect($text)->toContain($own->public_id)->not->toContain($other->public_id);

    localMcpCall($token, 'tools/call', ['name' => 'propose_plan', 'arguments' => []])->assertJsonPath('error.code', -32602);
});
