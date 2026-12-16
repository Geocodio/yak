<?php

namespace App\Mcp\Tools;

use App\Enums\DecisionState;
use App\Http\Resources\ThreadDecisionData;
use App\Mcp\ThreadTarget;
use App\Mcp\ThreadText;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ThreadDecision;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_decisions')]
#[Description('The decisions that wait for an answer in one thread: id, question and choices. Read only. Use the id that find_threads or list_threads returned.')]
class ListDecisions extends YakTool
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
        $reference = $request->get('thread');

        try {
            $target = ThreadTarget::read($caller, is_string($reference) ? $reference : '');
        } catch (ToolRefused $refusal) {
            return Response::text(ThreadText::answer($refusal->getMessage()));
        }

        $lines = ThreadDecision::query()->where('thread_id', $target->id)->whereIn('state', [DecisionState::Open, DecisionState::Variants])->orderBy('id')->get()
            ->map(function (ThreadDecision $decision) use ($target): string {
                $data = ThreadDecisionData::for($target, $decision);
                $choices = $data['titles'] !== null
                    ? $data['titles']['a'] . ' | ' . $data['titles']['b']
                    : ThreadText::oneLine($data['first']['text']) . ' | ' . ThreadText::oneLine($data['second']['text']);

                return "Decision {$data['id']} ({$data['state']}): " . ThreadText::oneLine($decision->choice_options['question'] ?? $data['reason']) . "\nChoices: " . $choices;
            });

        return Response::text(ThreadText::answer($lines->isEmpty() ? 'No open decisions.' : $lines->implode("\n"), $target, $caller->thread));
    }
}
