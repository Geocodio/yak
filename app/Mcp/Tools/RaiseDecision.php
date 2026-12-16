<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('raise_decision')]
#[Description('Raise a decision for the team when a new request would undo or contradict a request another person completed in this thread. Nothing is changed until a person decides.')]
class RaiseDecision extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'first_request' => $schema->string()->required(),
            'second_request' => $schema->string()->required(),
            'reason' => $schema->string()->required(),
        ];
    }
}
