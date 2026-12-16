<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Threads\ThreadCloseController;
use App\Jobs\Threads\CloseThreadJob;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('close_thread')]
#[Description('Close a thread. Yak saves its work and stops its sandbox in the background; the thread stays open if that fails.')]
class CloseThread extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread' => $schema->string()->required()];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $target = ThreadTarget::drive($caller, (string) $request->get('thread', ''));

        if (! $target->isOpen()) {
            return Response::text('That thread is already closed.');
        }

        $run = ActionRuns::startAndDispatch($target, ThreadCloseController::KIND, $person, fn (ActionRun $run) => CloseThreadJob::dispatch($run->id, $target->id, null));

        if ($run->wasRecentlyCreated) {
            ToolAttribution::record($caller, $target, 'thread.closed');
        }

        return Response::text('Closing the thread. Yak is saving its work and stopping the sandbox.');
    }
}
