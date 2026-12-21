<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('suggest_change')]
#[Description('Suggest a change to the settings of this automation, such as a limit, a repository, a write tool or a trigger, with the reason and the evidence. A person accepts or dismisses it. Nothing changes until they do. Only for a run of an automation.')]
class SuggestChange extends ThreadOnlyTool
{
    public function hiddenIn(Thread $thread): bool
    {
        return $thread->isChild() || $thread->automation_run_id === null;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'setting' => $schema->string()->required()->description('The setting to change, such as runs_per_day or start_mode.'),
            'from' => $schema->string()->description('The value now, as JSON.'),
            'to' => $schema->string()->required()->description('The value you suggest, as JSON.'),
            'why' => $schema->string()->required(),
            'evidence' => $schema->string()->description('What you saw that supports it, for example runs or links.'),
        ];
    }
}
