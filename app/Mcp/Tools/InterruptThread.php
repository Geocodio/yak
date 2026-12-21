<?php

namespace App\Mcp\Tools;

use App\Enums\ToolSource;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('interrupt_thread')]
#[Description('Stop the turn that is running in a thread. The thread keeps its work and waits for the next message.')]
class InterruptThread extends YakTool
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

        if (ThreadTurns::activeTurn($target) === null) {
            throw new ToolRefused('Nothing is running in that thread.');
        }

        ToolAttribution::around($caller, $target, fn () => app(ThreadTurns::class)->stop($target, $person, isByPerson: $caller->source === ToolSource::Device));

        return Response::text('Stopped.');
    }
}
