<?php

namespace App\Mcp\Tools;

use App\Enums\DecisionChoice;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ThreadDecision;
use App\Services\Threads\Decisions\ThreadDecisions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('answer_decision')]
#[Description('Settle a decision that waits in a thread. Use the decision id from list_decisions and choose first, second or both.')]
class AnswerDecision extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'thread' => $schema->string()->required(),
            'decision' => $schema->integer()->required(),
            'choice' => $schema->string()->enum(array_column(DecisionChoice::cases(), 'value'))->required(),
        ];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $target = ThreadTarget::drive($caller, (string) $request->get('thread', ''));

        if (! $target->isOpen()) {
            throw new ToolRefused('This thread is closed.');
        }

        ThreadTarget::carryFromCaller($caller, $target);
        $choice = DecisionChoice::tryFrom((string) $request->get('choice', '')) ?? throw new ToolRefused('Choose first, second or both.');
        $decision = ThreadDecision::query()->where('thread_id', $target->id)->whereKey((int) $request->get('decision', 0))->first()
            ?? throw new ToolRefused('That thread has no decision with that id. Use list_decisions to see them.');

        app(ThreadDecisions::class)->choose($target, $decision, $person, $choice);
        ToolAttribution::record($caller, $target, 'decision.chosen', ['text' => $choice->value]);

        return Response::text("Settled with {$choice->value}.");
    }
}
