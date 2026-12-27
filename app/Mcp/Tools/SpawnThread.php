<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use App\Services\Stacks\BriefFiles;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('spawn_thread')]
#[Description('Start one sub-thread: a helper with a place of its own for a piece of the work of this thread. For independent work that a person wants in a new, separate thread, use create_thread. Use it only when the work needs its own branch, another repository, its own pull request or its own preview. For parallel work in this checkout (research, exploring, building parts on the same branch), use your own Agent tool; for two or more pull requests side by side, use propose_plan. Kinds: `implement` gets its own sandbox and branch: without `repo` you merge its branch into yours when its result arrives, with `repo` (another repository) it opens its own pull request there. `mockup` gets its own sandbox and branch for design mockups and takes no `repo`. `research` is read-only with no branch or pull request, runs in the sandbox of this thread, and may take `repo` to look at another repository through a read-only checkout (without `repo` it sees the repositories of this thread). `general` is open-ended work without its own branch and takes no `repo`. To read another repository\'s code, start a `research` sub-thread with `repo`. The result of the sub-thread comes back to this thread as a message on its own. Do not wait or poll, and do not tell the person to go check it; end your reply and continue when the result arrives.')]
class SpawnThread extends ThreadOnlyTool
{
    public function hiddenIn(Thread $thread): bool
    {
        return $thread->isChild();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A short readable name in lowercase words joined by dashes, for example fix-dst-bug. It becomes the title of the sub-thread.')->required(),
            'brief' => $schema->string()->required(),
            'kind' => $schema->string()->enum(['implement', 'mockup', 'research', 'general'])->default('general'),
            'model' => $schema->string(),
            'effort' => $schema->string()->enum(['low', 'medium', 'high', 'xhigh', 'max']),
            'repo' => $schema->string(),
            'files' => $schema->array()->items($schema->string())->description(BriefFiles::DESCRIPTION),
        ];
    }
}
