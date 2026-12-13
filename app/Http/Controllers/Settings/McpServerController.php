<?php

namespace App\Http\Controllers\Settings;

use App\ClaudeCli;
use App\DataTransferObjects\McpServer;
use App\Exceptions\ClaudeCliException;
use App\Http\Controllers\Controller;
use App\Services\McpServerReader;
use Illuminate\Http\RedirectResponse;

class McpServerController extends Controller
{
    public function __construct(
        private readonly ClaudeCli $cli,
        private readonly McpServerReader $reader,
    ) {}

    public function index(): RedirectResponse
    {
        return redirect()->route('connections.index');
    }

    public function destroy(string $name): RedirectResponse
    {
        return $this->runSafely(function () use ($name) {
            $server = $this->reader->all()->first(fn (McpServer $s) => $s->name === $name && $s->source !== 'linear');

            if ($server === null) {
                throw new ClaudeCliException("{$name} was not found.");
            }

            if ($server->source === 'deploy') {
                throw new ClaudeCliException("{$name} is managed by Ansible.");
            }

            if ($server->source === 'plugin') {
                throw new ClaudeCliException("{$name} comes from the {$server->pluginName} plugin; remove it from Skills.");
            }

            // Best-effort: a server may not be logged in, and `mcp remove`
            // below is what actually matters for this action to succeed.
            $this->cli->exec('mcp logout ' . escapeshellarg($name));

            $this->runCli('mcp remove --scope user ' . escapeshellarg($name));

            return "Removed {$name}.";
        });
    }

    private function runCli(string $args, int $timeout = 60): void
    {
        $result = $this->cli->exec($args, $timeout);

        if (! $result->successful()) {
            $message = trim($result->errorOutput() ?: $result->output());

            throw new ClaudeCliException("claude {$args} failed: {$message}");
        }
    }

    private function runSafely(\Closure $action): RedirectResponse
    {
        try {
            $message = $action();
        } catch (ClaudeCliException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }
}
