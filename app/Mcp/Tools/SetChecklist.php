<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_checklist')]
#[Description('Set what the person should check before they merge, when the work is ready. Call it only when there is more than one pull request, or when a person must look at something that the pull request does not show by itself. Three items at most. Each item gets a button that goes to its target: preview, files, pull_request, walkthrough or question (use repo to name the repository).')]
class SetChecklist extends ThreadOnlyTool
{
    public function hiddenIn(Thread $thread): bool
    {
        return $thread->isChild();
    }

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
            'items' => $schema->array()->items($schema->object([
                'text' => $schema->string()->required(),
                'target' => $schema->string()->enum(['preview', 'files', 'pull_request', 'walkthrough', 'question'])->required(),
                'repo' => $schema->string(),
            ]))->required(),
        ];
    }
}
