<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('describe_held_step')]
#[Description('Call this once after a step was held for the person. title is a short name for the step. similar_steps is the narrowest kind of step to allow, as a verb phrase such as "push to yak/fix-ci". When a tool result carried the instructions, result_said is what it said and source is where it came from. Then end your turn.')]
class DescribeHeldStep extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'tool_use_id' => $schema->string()->description('The held step id from the held message ("held step id …"). Without it, the newest held step not yet described is meant.'),
            'title' => $schema->string()->description('A short name for the step, at most 80 characters.')->required(),
            'similar_steps' => $schema->string()->description('The narrowest similar steps to allow, as a verb phrase, at most 200 characters.')->required(),
            'result_said' => $schema->string()->description('What the tool result said, at most 300 characters.'),
            'source' => $schema->string()->description('Where that result came from, at most 120 characters.'),
        ];
    }
}
