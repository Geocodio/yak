<?php

namespace App\Mcp\Tools;

use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ThreadPlan;
use App\Services\Plans\ThreadPlans;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('approve_plan')]
#[Description('Start the plan of a thread, so Yak begins every part that is not left out.')]
class ApprovePlan extends YakTool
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
            throw new ToolRefused('This thread is closed.');
        }

        $plan = $target->isChild() ? null : ThreadPlan::query()->where('thread_id', $target->id)->first();

        if ($plan === null) {
            throw new ToolRefused('This thread has no plan.');
        }

        if (! ToolAttribution::around($caller, $target, fn (): bool => app(ThreadPlans::class)->start($plan, $person))) {
            throw new ToolRefused('The plan has already started.');
        }

        return Response::text('The plan started.');
    }
}
