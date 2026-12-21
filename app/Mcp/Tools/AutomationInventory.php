<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('automation_inventory')]
#[Description('List what an automation could use: the repositories the person may write to, the connections and their write tools, MCP servers, existing automations, and the team limits. Read it before you propose an automation. Only for a thread that sets up an automation.')]
class AutomationInventory extends ThreadOnlyTool
{
    public function hiddenIn(Thread $thread): bool
    {
        return ! $thread->is_automation_setup;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
