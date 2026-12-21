<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('start_thread')]
#[Description('Start a thread for work that this run found and that needs code or a closer look. kind fix opens a pull request, kind research reads and reports. key names the work: a thread with the same key is not started twice. Depending on the automation, the thread starts at once or waits as a draft for a person to start it. A limit that is reached comes back as a sentence that says why. Only for a run of an automation.')]
class StartThread extends ThreadOnlyTool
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
            'title' => $schema->string()->required(),
            'what' => $schema->string()->required()->description('What the thread should do, so that someone who has not seen this run can do it.'),
            'kind' => $schema->string()->enum(['fix', 'research'])->required(),
            'key' => $schema->string()->required()->description('A short name for this work, the same every time the same work comes up.'),
            'repo' => $schema->string()->description('The repository for the thread. Defaults to the repository of this run.'),
        ];
    }
}
