<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('record_reading')]
#[Description('Record a number from this run, such as open issues or seconds of CI time. Yak draws the numbers of all runs as a chart on the page of the automation. Only for a run of an automation.')]
class RecordReading extends ThreadOnlyTool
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
            'name' => $schema->string()->required()->description('The same name every time the same number is recorded.'),
            'value' => $schema->number()->required(),
            'unit' => $schema->string(),
        ];
    }
}
