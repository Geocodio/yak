<?php

namespace App\Services;

use App\DataTransferObjects\McpServer;
use App\Exceptions\ClaudeCliException;

/**
 * The servers of the host file and of the command line tool whose tokens still reach sandboxes. Reading the
 * command line tool's list runs `claude`, so this runs in a queued refresh, never in a request.
 */
class LegacyMcpServers
{
    public const CACHE_KEY = 'connections:legacy-servers';

    public function __construct(private readonly McpServerReader $reader) {}

    /**
     * @return array{servers: list<array<string, mixed>>, warning: ?string}
     */
    public function read(): array
    {
        $warning = null;

        try {
            $servers = $this->reader->deployServers()->concat($this->reader->userServers());
        } catch (ClaudeCliException $exception) {
            $warning = $exception->getMessage();
            $servers = $this->reader->deployServers();
        }

        $reaching = $this->reader->reachingSandbox(array_values($servers->map(fn (McpServer $server): string => $server->name)->all()));

        return [
            'servers' => array_values($servers
                ->filter(fn (McpServer $server): bool => in_array($server->name, $reaching, true))
                ->map(fn (McpServer $server): array => $server->toArray())
                ->all()),
            'warning' => $warning,
        ];
    }
}
