<?php

use App\ClaudeCli;
use App\Exceptions\ClaudeCliException;
use App\Services\McpServerReader;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\FakeProcessResult;

/** A reader whose `claude mcp list` gives this result; any other command fails the test. */
function mcpReaderOf(ProcessResult $result): McpServerReader
{
    return new McpServerReader(new class($result) extends ClaudeCli
    {
        public function __construct(private readonly ProcessResult $result) {}

        public function exec(string $args, int $timeout = 60): ProcessResult
        {
            expect([$args, $timeout])->toBe(['mcp list', 90]);

            return $this->result;
        }
    });
}

const MCP_LIST_FIXTURE = <<<'TXT'
Checking MCP server health…

claude.ai Notion: https://mcp.notion.com/mcp - ✔ Connected
plugin:figma:figma: https://mcp.figma.com/mcp (HTTP) - ! Needs authentication
plugin:linear:linear: https://mcp.linear.app/mcp (HTTP) - ! Needs authentication
playwright: npx @playwright/mcp@latest - ✔ Connected
context7: npx -y @upstash/context7-mcp - ✔ Connected
stripe: https://mcp.stripe.com - ✘ Failed to connect
local-thing: node ./server.js - ⏸ Pending approval
TXT;

it('parses every mark, plugin names, and the HTTP hint and skips the other lines', function () {
    $byName = mcpReaderOf(new FakeProcessResult(output: MCP_LIST_FIXTURE))->userServers()->keyBy('name');

    expect($byName)->toHaveCount(7)
        ->and($byName['claude.ai Notion']->toArray())->toBe([
            'name' => 'claude.ai Notion', 'displayName' => 'claude.ai Notion', 'target' => 'https://mcp.notion.com/mcp', 'transport' => 'http',
            'source' => 'user', 'pluginName' => null, 'status' => 'connected', 'detail' => null,
            'canConnect' => false, 'canLogout' => true, 'canRemove' => true, 'loginCommand' => 'yak-mcp login "claude.ai Notion"',
        ])
        ->and($byName['plugin:figma:figma']->toArray())->toBe([
            'name' => 'plugin:figma:figma', 'displayName' => 'figma', 'target' => 'https://mcp.figma.com/mcp', 'transport' => 'http',
            'source' => 'plugin', 'pluginName' => 'figma', 'status' => 'needs_auth', 'detail' => null,
            'canConnect' => true, 'canLogout' => false, 'canRemove' => false, 'loginCommand' => 'yak-mcp login plugin:figma:figma',
        ])
        ->and($byName['playwright']->transport)->toBe('stdio')
        ->and($byName['playwright']->target)->toBe('npx @playwright/mcp@latest')
        ->and($byName['playwright']->status)->toBe('connected')
        ->and($byName['playwright']->canLogout)->toBeFalse()
        ->and($byName['stripe']->status)->toBe('failed')
        ->and($byName['stripe']->detail)->toBe('Failed to connect')
        ->and($byName['local-thing']->status)->toBe('pending_approval');
});

it('throws when claude mcp list exits non-zero', function () {
    mcpReaderOf(new FakeProcessResult(errorOutput: 'not logged in', exitCode: 1))->userServers();
})->throws(ClaudeCliException::class, 'claude mcp list failed: not logged in');
