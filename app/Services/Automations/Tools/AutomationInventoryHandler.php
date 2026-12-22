<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationInventory;

/**
 * Serves `automation_inventory`: what the person who set up this thread may use in an automation. Owner: setup
 */
class AutomationInventoryHandler
{
    private const int MAX_REPOSITORIES = 200;

    public function __construct(private readonly AutomationInventory $inventory) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        $person = User::query()->find($thread->owner_user_id ?? $thread->created_by_user_id);

        if ($person === null || ! $thread->is_automation_setup) {
            return new YakToolResult(true, 'automation_inventory is only for a conversation that sets up an automation.');
        }

        $inventory = $this->inventory->for($person, thread: $thread);
        $inventory['repositories'] = array_slice($inventory['repositories'], 0, self::MAX_REPOSITORIES);
        $mcp = $this->inventory->mcpServers($person);

        return new YakToolResult(false, (string) json_encode([
            ...$inventory,
            'mcp_servers' => $mcp['servers'],
            'mcp_servers_state' => $mcp['state'] === 'loading' ? 'Yak is still reading them. Ask again in a moment if they matter.' : $mcp['state'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
