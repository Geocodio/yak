<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('finish_run')]
#[Description('End a run of an automation. Call it last, exactly once. Use outcome nothing when nothing needs a person: the thread closes quietly and nobody is told. Use outcome result when there is something to report, with a one-line headline: Yak sends it to the people who asked to be told. Use outcome finished when the work of this automation is done for good: the automation turns itself off, with the headline as the reason. Do not call it in an ordinary thread.')]
class FinishRun extends ThreadOnlyTool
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
            'outcome' => $schema->string()->enum(['nothing', 'result', 'finished'])->required(),
            'headline' => $schema->string(),
        ];
    }
}
