<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use App\Services\Stacks\BriefFiles;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('propose_plan')]
#[Description('Split work into parts that two or more sub-threads do side by side, each with its own branch and pull request, in this thread\'s repository or another. Use it only when that is better than doing the work here: this thread can also change several repositories itself. Yak checks the plan and starts all parts at once, unless wait_for_approval is true; set that only when the person asked to see the plan first. The parts write all of that code, also in this thread\'s own repository; you stay free to talk. Call it again to correct a plan: while it waits for Start, send the whole list, because it replaces the old one. Once it runs, send every part that has not started and any new one; a part that runs keeps its brief and is never stopped, and merge_after may name it. Set needs_joint_test only when the parts must work together across repositories.')]
class ProposePlan extends ThreadOnlyTool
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
            'headline' => $schema->string()->description('The whole job in one short line.')->required(),
            'parts' => $schema->array()->items($schema->object([
                'key' => $schema->string()->description('A short id for this part, such as api. merge_after names other parts by it. Keep the same key when you send the plan again.')->required(),
                'name' => $schema->string()->description('One to three words for the card on the board, such as Export API.')->required(),
                'title' => $schema->string()->description('What this part does, as one sentence a person reads on the board and at the top of the sub-thread.')->required(),
                'repo' => $schema->string()->description('The repository this part changes, as owner/name.')->required(),
                'brief' => $schema->string()->description('The full instructions. The sub-thread sees nothing else of this conversation, so name the goal, the files or pages, what the other parts provide, and how to check the result.')->required(),
                'model' => $schema->string()->description('haiku for small mechanical edits, sonnet for most work, opus for work that needs hard design or debugging. Leave it out for the default.'),
                'effort' => $schema->string()->enum(['low', 'medium', 'high', 'xhigh', 'max'])->description('Leave it out unless the part is unusually easy or hard.'),
                'merge_after' => $schema->array()->items($schema->string())->description('Keys of the parts whose pull requests must be merged before this one. It orders the merges only; all parts start at once.'),
                'files' => $schema->array()->items($schema->string())->description(BriefFiles::DESCRIPTION),
                'why' => $schema->string()->description('One line for the person on why this part merges after the others.'),
            ]))->min(1)->max(12)->required(),
            'wait_for_approval' => $schema->boolean()->description('Off by default. A correction keeps what the plan has.'),
            'needs_joint_test' => $schema->boolean()->description('Off by default. A correction keeps what the plan has.'),
        ];
    }
}
