<?php

namespace App\Mcp\Tools;

use App\Enums\PublicTextCheckKind;
use App\Enums\ToolSource;
use App\Http\Requests\Api\App\StoreThreadClarificationAnswersRequest;
use App\Http\Requests\Tasks\StoreClarificationAnswersRequest;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\PendingSteeringMessage;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\ThreadLiveQuestions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('answer_question')]
#[Description('Answer the questions a thread is waiting on. Give the question ids from thread_status, each with the chosen options or your own text.')]
class AnswerQuestion extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'thread' => $schema->string()->required(),
            'answers' => $schema->object()->description('Question id to {choices?: string[], other?: string}.')->required(),
            'note' => $schema->string(),
        ];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $target = ThreadTarget::drive($caller, (string) $request->get('thread', ''));
        $head = $target->headTask() ?? throw new ToolRefused(StoreThreadClarificationAnswersRequest::CLOSED_SENTENCE);

        $raw = ['answers' => $request->get('answers'), 'note' => $request->get('note')];
        Validator::make($raw, ['answers' => ['required', 'array', 'max:10'], ...StoreClarificationAnswersRequest::answerRules()])->validate();

        $answers = collect((array) $request->get('answers', []))
            ->filter(fn (mixed $answer): bool => is_array($answer))
            ->map(fn (array $answer): array => [
                'choices' => array_values(array_filter((array) ($answer['choices'] ?? []), is_string(...))),
                'other' => trim((string) ($answer['other'] ?? '')) !== '' ? trim((string) $answer['other']) : null,
            ]);
        $problems = StoreClarificationAnswersRequest::answerProblems($head, $answers->all());

        if ($problems !== []) {
            throw new ToolRefused(implode(' ', $problems));
        }

        $note = $request->get('note');
        $answers = $answers->filter(fn (array $answer): bool => $answer['choices'] !== [] || $answer['other'] !== null)->all();

        $note = is_string($note) && trim($note) !== '' ? mb_substr(trim($note), 0, 2000) : null;
        $freeText = collect($answers)->map(fn (array $answer): ?string => $answer['other'])->push($note)->filter()->implode("\n");

        // Chosen options are fixed labels; only the person's own words wait for a check.
        $waiting = null;

        if ($freeText === '') {
            ThreadTarget::carryFromCaller($caller, $target);
        } else {
            $waiting = ThreadTarget::carryTextFromCaller($caller, $target, $freeText, PublicTextCheckKind::Answer, ['answers' => $answers, 'note' => $note]);
        }

        if ($waiting !== null) {
            return Response::text($waiting);
        }

        $via = $caller->source === ToolSource::Device ? 'mcp' : PendingSteeringMessage::AGENT_SOURCE;

        if (! app(ClarificationAnswerSubmitter::class)->submit($head, $answers, $note, $person->name, $via, $person)) {
            throw new ToolRefused(ThreadLiveQuestions::mayReachClaude($head, $person, $via) ? StoreThreadClarificationAnswersRequest::CLOSED_SENTENCE : HoldAnswerers::refusal($target, $person)->getMessage());
        }

        ToolAttribution::record($caller, $target, 'question.answered');

        return Response::text('Sent to Yak.');
    }
}
