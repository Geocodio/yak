<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Models\ReviewAddressItem;
use App\Models\Thread;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('ask_review_questions')]
#[Description('Put review questions on the thread\'s review question card. Ask only what the repository cannot answer: a product or UX choice with more than one reasonable answer, a fact about production or another system, conflicting feedback from two people, or a fix that would grow well beyond the pull request. Each step names its item, says why you ask, and marks the option you recommend. The turn does not pause: keep fixing the clear items; the answers arrive as a message.')]
class AskReviewQuestions extends ReviewTool
{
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
            'steps' => $schema->array()->items(self::stepSchema($schema))->required(),
        ];
    }

    public static function stepSchema(JsonSchema $schema): Type
    {
        return $schema->object([
            'item' => $schema->string(),
            'pr' => $schema->integer(),
            'header' => $schema->string()->required(),
            'question' => $schema->string()->required(),
            'why' => $schema->string(),
            'multi_select' => $schema->boolean(),
            'options' => $schema->array()->items($schema->object([
                'label' => $schema->string()->required(),
                'description' => $schema->string(),
                'recommended' => $schema->boolean(),
            ]))->required(),
        ]);
    }

    public function __construct(private readonly ReviewQuestionCards $cards) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $steps = array_values(array_filter((array) $request->get('steps'), is_array(...)));
        $ids = $this->cards->ask($thread, ThreadTurns::activeTurn($thread), $steps);
        self::markAsking($thread, $steps);

        return Response::text('The card shows ' . count($ids) . ' new ' . (count($ids) === 1 ? 'step' : 'steps') . ' (' . implode(', ', $ids) . '). Do not wait for the answers: go on with the clear items. The answers arrive as a message.');
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public static function markAsking(Thread $thread, array $steps): void
    {
        $keys = array_values(array_filter(array_map(fn (array $step): string => (string) ($step['item'] ?? ''), $steps)));

        if ($keys !== []) {
            ReviewAddressItem::query()->where('thread_id', $thread->id)->whereIn('item_key', $keys)->whereIn('status', ['queued', 'fixing', 'held'])->whereNull('taken_off_by_user_id')
                ->where('task_run_id', ReviewAddressItem::query()->where('thread_id', $thread->id)->max('task_run_id'))
                ->update(['status' => 'asking']);
        }
    }
}
