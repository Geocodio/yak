<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_merge_order')]
#[Description('Set the order to merge this thread\'s pull requests, first to merge first. List each repository once.')]
class SetMergeOrder extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'repos' => $schema->array()->items($schema->string())->required(),
        ];
    }
}
