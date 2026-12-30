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
#[Description('Put questions about the feedback on the thread\'s question card. Ask only what the repository cannot answer: a product or UX choice with more than one reasonable answer, a fact about production or another system, conflicting feedback from two people, or a fix that would grow well beyond the pull request. Each step names its item, says in plain words what you found and why it matters, says what each option would do (with an example when it helps), and marks the option you recommend with the reason. When it helps a person answer, attach a shared file with ![caption](file.png) at the end of the question or in an option\'s preview: a screenshot or render of each option for a visible choice, sample output for data, a drawn SVG diagram for a flow (never Mermaid), code for a code choice. When a sentence is enough, attach nothing. The turn does not pause: keep fixing the clear items; the answers arrive as a message.')]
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
            'question' => $schema->string()->description('At most 600 characters. To help a person answer, end it with shared files as ![caption](file.png): an image, sample output, an SVG diagram (never Mermaid) or code. Attach nothing when a sentence is enough.')->required(),
            'found' => $schema->string()->description('What you found, in one or two plain sentences a person can read without the findings.'),
            'why' => $schema->string()->description('Why it matters: what goes wrong for people if it stays as it is.'),
            'recommendation' => $schema->string()->description('Why you recommend the option you marked, in one sentence.'),
            'multi_select' => $schema->boolean(),
            'options' => $schema->array()->items($schema->object([
                'label' => $schema->string()->required(),
                'example' => $schema->string()->description('A short concrete example of the result, such as a file name.'),
                'description' => $schema->string()->description('What would happen if the person picks this option.'),
                'recommended' => $schema->boolean(),
                'preview' => $schema->string()->description('What this option gives: ![caption](file.png) of a render of it, sample output, a diagram or code, with a line of text if needed. Never a decorative picture.'),
            ]))->required(),
        ]);
    }

    public function __construct(private readonly ReviewQuestionCards $cards) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $steps = array_values(array_filter((array) $request->get('steps'), is_array(...)));
        $missing = [];
        $ids = $this->cards->ask($thread, ThreadTurns::activeTurn($thread), $steps, $missing);
        self::markAsking($thread, $steps);

        return Response::text('The card shows ' . count($ids) . ' new ' . (count($ids) === 1 ? 'step' : 'steps') . ' (' . implode(', ', $ids) . '). Do not wait for the answers: go on with the clear items. The answers arrive as a message.' . self::missingNote($missing));
    }

    /**
     * @param  list<string>  $missing
     */
    public static function missingNote(array $missing): string
    {
        return $missing === [] ? '' : ' These files are not shared, so the card shows no image for them: ' . implode(', ', $missing) . '. Put them in .yak-artifacts/shared/, then ask again with update_review_questions (remove the step and add it again).';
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
