<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add_repository')]
#[Description('Add a repository to this thread and work on it here. Use role changes when you will edit it: it gets its own branch and pull request. Use role context for one you only read.')]
class AddRepository extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'repo' => $schema->string()->required(),
            'role' => $schema->string()->enum(['changes', 'context'])->default('changes'),
            'reason' => $schema->string(),
        ];
    }
}
