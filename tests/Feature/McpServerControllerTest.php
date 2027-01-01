<?php

use App\Jobs\Settings\RunSkillActionJob;
use App\Models\ActionRun;
use App\Models\Connection;
use App\Models\LinearOauthConnection;
use App\Models\User;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;

const CONTROLLER_MCP_LIST_FIXTURE = <<<'TXT'
Checking MCP server health…

linear: https://mcp.linear.app/mcp (HTTP) - ✔ Connected
plugin:figma:figma: https://mcp.figma.com/mcp (HTTP) - ! Needs authentication
TXT;

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
    Process::fake([
        '*mcp list*' => Process::result(output: CONTROLLER_MCP_LIST_FIXTURE),
        '*' => Process::result(),
    ]);
    config()->set('yak.mcp_config_path', null);
});

/**
 * Opens the Connections page twice: the first request queues the background read of the legacy servers (the
 * sync queue runs it at once), the second shows what it read. Returns the page's `legacyServers` prop.
 *
 * @return array{state: string, data: array{servers: list<array<string, mixed>>, warning: ?string}|null}
 */
function readLegacyServers(): array
{
    test()->get(route('connections.index'));

    return test()->get(route('connections.index'))->viewData('page')['props']['legacyServers'];
}

/**
 * @return list<array<string, mixed>>
 */
function requestMcpServers(): array
{
    return readLegacyServers()['data']['servers'];
}

function mcpRemoveRun(string $name): ActionRun
{
    return ActionRun::query()->where('kind', RunSkillActionJob::runKind('mcp-remove', $name))->firstOrFail();
}

it('sends the old MCP servers address to the connections page', function () {
    $this->get(route('mcp'))->assertRedirect(route('connections.index'));
});

it('lists user and plugin servers as legacy servers on the connections page, read in the background', function () {
    $this->get(route('connections.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Settings/Connections', false)->where('legacyServers.state', 'loading')->where('legacyServers.data', null));

    $byName = collect(requestMcpServers())->keyBy('name');

    expect($byName->keys()->all())->toBe(['linear', 'plugin:figma:figma'])
        ->and($byName['plugin:figma:figma']['source'])->toBe('plugin')
        ->and($byName['plugin:figma:figma']['status'])->toBe('needs_auth');
});

it('lists deploy-config servers as legacy servers that cannot be removed', function () {
    $tmp = sys_get_temp_dir() . '/yak-mcp-controller-' . uniqid();
    File::makeDirectory($tmp, recursive: true);
    File::put($tmp . '/mcp.json', json_encode([
        'mcpServers' => ['deploy-one' => ['type' => 'http', 'url' => 'https://mcp.example.com']],
    ]));
    config()->set('yak.mcp_config_path', $tmp . '/mcp.json');

    $byName = collect(requestMcpServers())->keyBy('name');

    expect($byName['deploy-one']['status'])->toBe('token')
        ->and($byName['deploy-one']['source'])->toBe('deploy')
        ->and($byName['deploy-one']['canRemove'])->toBeFalse();

    File::deleteDirectory($tmp);
});

it('leaves out a legacy server that an active connection replaces', function () {
    $tmp = sys_get_temp_dir() . '/yak-mcp-controller-' . uniqid();
    File::makeDirectory($tmp, recursive: true);
    File::put($tmp . '/mcp.json', json_encode(['mcpServers' => ['analytics' => ['type' => 'http', 'url' => 'https://mcp.example.com'], 'other' => ['type' => 'http', 'url' => 'https://mcp.example.com/o']]]));
    config()->set('yak.mcp_config_path', $tmp . '/mcp.json');
    Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics']);

    $names = collect(requestMcpServers())->pluck('name');

    expect($names->all())->toContain('other')->not->toContain('analytics');

    File::deleteDirectory($tmp);
});

it('lists exactly the servers of the host file that a sandbox gets', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'host-mcp-');
    $servers = array_fill_keys(['linear', 'billing', 'docs', 'plain', 'removed'], ['type' => 'http', 'url' => 'https://mcp.example.com']);
    File::put($path, json_encode(['mcpServers' => $servers]));
    config()->set('yak.mcp_config_path', $path);
    LinearOauthConnection::factory()->create();
    Connection::factory()->sensitive()->create(['name' => 'Billing', 'slug' => 'billing', 'is_active' => false, 'tools' => null]);
    Connection::factory()->create(['name' => 'Docs', 'slug' => 'docs', 'is_active' => false]);
    $removed = Connection::factory()->sensitive()->create(['name' => 'Removed', 'slug' => 'removed']);
    $this->actingAs(User::factory()->admin()->create())->delete(route('connections.destroy', $removed))->assertRedirect();
    $pushed = [];
    Process::fake(function ($process) use (&$pushed) {
        if (preg_match("/incus file push '([^']+)'/", (string) $process->command, $matches) === 1) {
            $pushed = array_keys(json_decode((string) file_get_contents($matches[1]), true)['mcpServers']);
        }

        return Process::result();
    });

    app(IncusSandboxManager::class)->pushMcpConfig('yak-task-1');

    expect($pushed)->toBe(['linear', 'docs', 'plain'])
        ->and(collect(requestMcpServers())->pluck('name')->all())->toBe($pushed);

    File::delete($path);
});

it('warns and omits user/plugin servers when claude mcp list fails', function () {
    Process::fake(['*mcp list*' => Process::result(output: '', errorOutput: 'not logged in', exitCode: 1)]);

    $legacy = readLegacyServers();

    expect($legacy['data']['servers'])->toBe([])
        ->and($legacy['data']['warning'])->not->toBeNull();
});

it('refuses to remove a deploy-config server', function () {
    $tmp = sys_get_temp_dir() . '/yak-mcp-controller-' . uniqid();
    File::makeDirectory($tmp, recursive: true);
    File::put($tmp . '/mcp.json', json_encode([
        'mcpServers' => ['deploy-one' => ['type' => 'http', 'url' => 'https://mcp.example.com']],
    ]));
    config()->set('yak.mcp_config_path', $tmp . '/mcp.json');

    $this->delete(route('mcp.destroy', ['name' => 'deploy-one']))
        ->assertRedirect();

    expect(mcpRemoveRun('deploy-one')->status)->toBe('failed')
        ->and((string) mcpRemoveRun('deploy-one')->message)->toContain('managed by Ansible');
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'mcp remove'));

    File::deleteDirectory($tmp);
});

it('refuses to remove a plugin server', function () {
    $this->delete(route('mcp.destroy', ['name' => 'plugin:figma:figma']))
        ->assertRedirect();

    expect(mcpRemoveRun('plugin:figma:figma')->status)->toBe('failed');
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'mcp remove'));
});

it('removes a user server, ignoring logout failure', function () {
    Process::fake([
        '*mcp logout*' => Process::result(exitCode: 1, errorOutput: 'not connected'),
        '*mcp remove*' => Process::result(),
        '*mcp list*' => Process::result(output: CONTROLLER_MCP_LIST_FIXTURE),
    ]);

    $this->delete(route('mcp.destroy', ['name' => 'linear']))
        ->assertRedirect();

    expect(mcpRemoveRun('linear')->status)->toBe('done');

    Process::assertRan(fn ($process) => str_contains($process->command, "mcp remove --scope user 'linear'"));
});

it('removes a user linear server while the managed Linear server is listed', function () {
    $tmp = sys_get_temp_dir() . '/yak-mcp-controller-' . uniqid();
    File::makeDirectory($tmp, recursive: true);
    File::put($tmp . '/mcp.json', json_encode(['mcpServers' => ['context7' => ['command' => 'npx']]]));
    config()->set('yak.mcp_config_path', $tmp . '/mcp.json');
    LinearOauthConnection::factory()->create();

    $this->delete(route('mcp.destroy', ['name' => 'linear']))
        ->assertRedirect();

    expect(mcpRemoveRun('linear')->status)->toBe('done');

    Process::assertRan(fn ($process) => str_contains($process->command, "mcp remove --scope user 'linear'"));

    File::deleteDirectory($tmp);
});

it('lets only an admin remove a server', function () {
    $this->actingAs(User::factory()->create())->delete(route('mcp.destroy', ['name' => 'linear']))->assertForbidden();

    expect(ActionRun::query()->count())->toBe(0);
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'mcp remove'));
});
