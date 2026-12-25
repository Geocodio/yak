<?php

namespace App\Mcp\Servers;

use App\Mcp\YakToolCatalog;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;

/**
 * The MCP server Claude Code on a person's computer talks to, with the Yak tools that work outside a thread.
 */
class YakServer extends Server
{
    protected string $name = 'Yak';

    protected string $version = '1.0.0';

    protected string $instructions = 'Yak tools for starting, finding, reading and steering your Yak threads from this computer.';

    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $this->tools = YakToolCatalog::all();
    }
}
