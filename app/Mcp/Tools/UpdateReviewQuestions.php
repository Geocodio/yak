<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_review_questions')]
#[Description('Change the open review question card: `add` new steps (shown as New; answers already given stay) or `remove` steps by id with a one-line reason the card shows, such as "Deep review withdrew this finding" or "Settled by Priya\'s comment".')]
class UpdateReviewQuestions extends ReviewTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'add' => $schema->array()->items(AskReviewQuestions::stepSchema($schema)),
            'remove' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'reason' => $schema->string()->required(),
            ])),
        ];
    }

    public function __construct(private readonly ReviewQuestionCards $cards) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $add = array_values(array_filter((array) $request->get('add'), is_array(...)));
        $missing = [];
        $remove = array_values(array_filter((array) $request->get('remove'), fn (mixed $removal): bool => is_array($removal) && is_string($removal['id'] ?? null)));

        if ($add === [] && $remove === []) {
            throw new ToolRefused('Give steps to add or to remove.');
        }

        $removed = $this->cards->remove($thread, array_map(fn (array $removal): array => ['id' => (string) $removal['id'], 'reason' => (string) ($removal['reason'] ?? '')], $remove));
        $added = $add === [] ? [] : $this->cards->ask($thread, ThreadTurns::activeTurn($thread), $add, $missing);
        AskReviewQuestions::markAsking($thread, $add);

        return Response::text(trim(($added === [] ? '' : 'Added ' . implode(', ', $added) . '. ') . ($remove === [] ? '' : "Removed {$removed}.") . AskReviewQuestions::missingNote($missing)));
    }
}
