<?php

use App\Models\LinearOauthConnection;
use App\Services\McpServerReader;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/yak-mcp-reader-' . uniqid();
    File::makeDirectory($this->tmp, recursive: true);
});

afterEach(function () {
    File::deleteDirectory($this->tmp);
});

it('reads deploy servers from the configured JSON file', function () {
    File::put($this->tmp . '/mcp.json', json_encode([
        'mcpServers' => [
            'deploy-http' => ['type' => 'http', 'url' => 'https://mcp.example.com/mcp'],
            'deploy-stdio' => ['command' => 'npx', 'args' => ['-y', 'some-server']],
        ],
    ]));
    config()->set('yak.mcp_config_path', $this->tmp . '/mcp.json');

    $byName = app(McpServerReader::class)->deployServers()->keyBy('name');

    expect($byName)->toHaveCount(2)
        ->and($byName['deploy-http']->status)->toBe('token')
        ->and($byName['deploy-http']->source)->toBe('deploy')
        ->and($byName['deploy-http']->transport)->toBe('http')
        ->and($byName['deploy-http']->target)->toBe('https://mcp.example.com/mcp')
        ->and($byName['deploy-http']->canConnect)->toBeFalse()
        ->and($byName['deploy-http']->canRemove)->toBeFalse()
        ->and($byName['deploy-stdio']->transport)->toBe('stdio')
        ->and($byName['deploy-stdio']->target)->toBe('npx -y some-server');
});

it('returns no deploy servers without a readable config file', function (?string $file, ?string $content) {
    if ($content !== null) {
        File::put("{$this->tmp}/{$file}", $content);
    }
    config()->set('yak.mcp_config_path', $file === null ? null : "{$this->tmp}/{$file}");

    expect(app(McpServerReader::class)->deployServers())->toHaveCount(0);
})->with([
    'no path set' => [null, null],
    'missing file' => ['missing.json', null],
    'invalid JSON' => ['broken.json', 'not json'],
]);

it('lists only the servers of the deploy file, not the Linear connection', function (string $name, array $server) {
    File::put($this->tmp . '/mcp.json', json_encode(['mcpServers' => [$name => $server]]));
    config()->set('yak.mcp_config_path', $this->tmp . '/mcp.json');
    LinearOauthConnection::factory()->create();

    $servers = app(McpServerReader::class)->deployServers();

    expect($servers->pluck('name')->all())->toBe([$name])
        ->and($servers->pluck('source')->all())->toBe(['deploy']);
})->with([
    'another server' => ['context7', ['command' => 'npx']],
    'linear itself' => ['linear', ['type' => 'http', 'url' => 'https://example.test']],
]);
