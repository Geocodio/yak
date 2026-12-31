<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_remaining_work')]
#[Description('Say what is still to do in this thread after its open pull requests, in one short line a person reads next to the Merge button, such as "the settings page and the docs". The merge of the last one then keeps the thread open, and Yak starts your next turn with this text, so name the work that comes next. Call it when work that the person asked for or agreed to comes after these pull requests, or when they ask to keep the thread open. Send an empty `text` as soon as nothing is left. Leave out ideas nobody asked for, review feedback on the open pull requests, and work that a sub-thread or a plan part already does: Yak knows about that.')]
class SetRemainingWork extends ThreadOnlyTool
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
            'text' => $schema->string()->required(),
        ];
    }
}
