<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Models\Thread;
use App\Services\Stacks\StackListing;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_threads')]
#[Description('List the threads in this project.')]
class ListThreads extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function shouldRegister(Request $request): bool
    {
        return app()->bound(ToolCaller::class) && app(ToolCaller::class)->thread !== null;
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());

        if ($thread->hasPublicRepoLimits()) {
            return Response::text($this->listWithinLimits($thread));
        }

        $lines = array_map(
            fn (array $row): string => "- {$row['name']} ({$row['kind']}, {$row['state']})" . ($row['repo'] === null ? '' : " in {$row['repo']}" . ($row['pullRequestUrl'] === null ? '' : ", {$row['pullRequestUrl']}")) . ($row['latestResult'] === null ? '' : ": {$row['latestResult']}"),
            StackListing::for($thread),
        );

        return Response::text(implode("\n", $lines));
    }

    /**
     * A limited sub-thread sees itself and its parent, by role and never by name. A limited main thread sees itself
     * and the name, kind and state of each sub-thread that has limits, and no result, repo or pull request.
     */
    private function listWithinLimits(Thread $thread): string
    {
        $lines = ["- this thread ({$thread->kind->value}, " . StackListing::state($thread) . ')'];

        if ($thread->isChild()) {
            $parent = Thread::query()->withoutGlobalScopes()->find($thread->parent_thread_id);

            if ($parent !== null) {
                $lines[] = "- parent ({$parent->kind->value}, " . StackListing::state($parent) . ')';
            }

            return implode("\n", $lines);
        }

        foreach (Thread::query()->where('root_thread_id', $thread->id)->orderBy('id')->get() as $child) {
            if ($child->hasPublicRepoLimits()) {
                $lines[] = "- {$child->name} ({$child->kind->value}, " . StackListing::state($child) . ')';
            }
        }

        return implode("\n", $lines);
    }
}
