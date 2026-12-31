<?php

use App\Models\Connection;
use App\Models\LinearOauthConnection;
use App\Models\User;
use App\Services\IncusSandboxManager;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/**
 * Push the MCP config with a fake Process and return the JSON that would
 * land in the sandbox, read while the pushed file still exists.
 *
 * @return array<string, mixed>
 */
function pushedMcpConfig(array $hostConfig): array
{
    $hostPath = (string) tempnam(sys_get_temp_dir(), 'host-mcp-');
    file_put_contents($hostPath, json_encode($hostConfig));
    config()->set('yak.mcp_config_path', $hostPath);

    $pushed = null;
    Process::fake(function (PendingProcess $process) use (&$pushed) {
        if (preg_match("/incus file push '([^']+)'/", (string) $process->command, $matches) === 1) {
            $pushed = json_decode((string) file_get_contents($matches[1]), true);
        }

        return Process::result();
    });

    app(IncusSandboxManager::class)->pushMcpConfig('yak-task-1');
    unlink($hostPath);

    return $pushed;
}

it('does not write Linear into the sandbox file, because the connection serves it', function () {
    LinearOauthConnection::factory()->create(['access_token' => 'lin_app_token']);

    $config = pushedMcpConfig(['mcpServers' => ['context7' => ['command' => 'npx']]]);

    expect($config)->toBe(['mcpServers' => ['context7' => ['command' => 'npx']]])
        ->and(json_encode($config))->not->toContain('lin_app_token');
});

it('leaves out a server with the same name as an active connection', function () {
    Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics']);
    Connection::factory()->create(['name' => 'Docs', 'slug' => 'docs', 'is_active' => false]);

    $config = pushedMcpConfig(['mcpServers' => ['analytics' => ['type' => 'http', 'url' => 'https://a.test'], 'docs' => ['command' => 'npx'], 'context7' => ['command' => 'npx']]]);

    expect(array_keys($config['mcpServers']))->toBe(['docs', 'context7']);
});

it('leaves out a server whose connection has not read its tools yet', function () {
    Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics', 'tools' => null, 'tools_checked_at' => null]);

    $config = pushedMcpConfig(['mcpServers' => ['analytics' => ['type' => 'http', 'url' => 'https://a.test']]]);

    expect($config['mcpServers'])->toBe([]);
});

it('never writes the token of a server whose connection has rules, also when that connection is off, unread or removed', function (array $rules, array $state) {
    $connection = Connection::factory()->create(['name' => 'Google Analytics', 'slug' => 'google-analytics', 'tools' => null, 'tools_checked_at' => null, ...$rules, 'is_active' => $state['is_active']]);

    if ($state['is_removed']) {
        $this->actingAs(User::factory()->admin()->create())->delete(route('connections.destroy', $connection))->assertRedirect();
    }

    $config = pushedMcpConfig(['mcpServers' => ['google_analytics' => ['type' => 'http', 'url' => 'https://a.test', 'headers' => ['Authorization' => 'Bearer host-token']], 'context7' => ['command' => 'npx']]]);

    expect(array_keys($config['mcpServers']))->toBe(['context7'])->and(json_encode($config))->not->toContain('host-token');
})->with([
    'sensitive' => [['is_sensitive' => true]],
    'for chosen people' => [['access' => 'chosen']],
    'with personal accounts' => [['account_mode' => 'personal']],
    'with a list of allowed tools' => [['allowed_tools' => ['read_*']]],
])->with([
    'on, tools not read' => [['is_active' => true, 'is_removed' => false]],
    'off' => [['is_active' => false, 'is_removed' => false]],
    'removed' => [['is_active' => true, 'is_removed' => true]],
]);

it('pushes the host MCP config unchanged when Linear is not connected', function () {
    $config = pushedMcpConfig(['mcpServers' => ['context7' => ['command' => 'npx']]]);

    expect($config)->toBe(['mcpServers' => ['context7' => ['command' => 'npx']]]);
});

it('hands the pushed MCP config to the yak user', function () {
    pushedMcpConfig(['mcpServers' => []]);

    Process::assertRan(fn (PendingProcess $process) => str_contains((string) $process->command, 'chown yak:yak /home/yak/mcp-config.json'));
});

it('keeps a linear server of the host MCP config only until the open Linear connection has read its tools', function () {
    LinearOauthConnection::factory()->create();
    $host = ['mcpServers' => ['linear' => ['type' => 'http', 'url' => 'https://example.test']]];

    expect(pushedMcpConfig($host)['mcpServers'])->toHaveKey('linear');

    $linear = Connection::query()->sole();
    $linear->update(['is_sensitive' => true]);
    expect(pushedMcpConfig($host)['mcpServers'])->toBe([]);

    $linear->update(['is_sensitive' => false, 'tools' => [['name' => 'list_issues', 'description' => '', 'inputSchema' => []]]]);
    expect(pushedMcpConfig($host)['mcpServers'])->toBe([]);
});

it('keeps a linear server of the host MCP config while Linear is not connected', function () {
    $config = pushedMcpConfig(['mcpServers' => ['linear' => ['type' => 'http', 'url' => 'https://example.test']]]);

    expect($config['mcpServers']['linear'])->toBe(['type' => 'http', 'url' => 'https://example.test']);
});
