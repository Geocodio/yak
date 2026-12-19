<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('schedule_follow_up')]
#[Description('Ask for one more run of this automation in a number of days, with a note on why. It counts toward the runs a day. Only for a run of an automation.')]
class ScheduleFollowUp extends ThreadOnlyTool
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
            'in_days' => $schema->integer()->min(1)->max(30)->required(),
            'why' => $schema->string()->required(),
        ];
    }
}
