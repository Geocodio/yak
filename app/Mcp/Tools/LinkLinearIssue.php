<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('link_linear_issue')]
#[Description('Link a Linear ticket to this thread. Call it right after you create a ticket for this work, or when the person names one.')]
class LinkLinearIssue extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issue' => $schema->string()->description('Identifier such as ENG-123, or the ticket link.')->required(),
            'created' => $schema->boolean()->description('True when you created the ticket in this turn.')->required(),
            'request' => $schema->string()->description('In an idea: the build file that the ticket was made from, such as build.md.'),
        ];
    }
}
