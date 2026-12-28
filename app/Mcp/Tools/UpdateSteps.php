<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_steps')]
#[Description('Show the person a short list of the steps of your work and where you are. Keep it when the work has more than three steps; skip it for small tasks. Send it in the same message as your other tool calls. Each call replaces the whole list (30 steps at most), so send every step each time with its state. Keep each title to a few words: the thread list shows the step you are at.')]
class UpdateSteps extends ThreadOnlyTool
{
    public function loadedAtStart(): bool
    {
        return true;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'steps' => $schema->array()->items($schema->object([
                'title' => $schema->string()->required(),
                'state' => $schema->string()->enum(['pending', 'active', 'done'])->required(),
            ]))->max(30)->required(),
        ];
    }
}
