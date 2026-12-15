<?php

namespace App\Http\Requests\Tasks;

use App\DataTransferObjects\ClarificationQuestion;
use App\Models\YakTask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreClarificationAnswersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'decide' => ['sometimes', 'boolean'],
            'cancel' => ['sometimes', 'boolean'],
            'answers' => [Rule::requiredIf(! $this->boolean('decide') && ! $this->boolean('cancel')), 'array', 'max:10'],
            ...self::answerRules(),
        ];
    }

    /**
     * The size and shape limits of the answers and the note.
     *
     * @return array<string, array<int, string>>
     */
    public static function answerRules(): array
    {
        return [
            'answers.*' => ['array'],
            'answers.*.choices' => ['present', 'array', 'max:' . ClarificationQuestion::MAX_OPTIONS],
            'answers.*.choices.*' => ['string', 'max:500'],
            'answers.*.other' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->wantsClaudeToDecide() || $this->wantsToCancel()) {
                return;
            }

            foreach (self::answerProblems($this->head(), (array) $this->input('answers', [])) as $key => $problem) {
                $validator->errors()->add($key, $problem);
            }
        }];
    }

    /**
     * What is wrong with the answers to the questions the task waits on, by field. Nothing is wrong when no question waits.
     *
     * @param  array<array-key, mixed>  $answers
     * @return array<string, string>
     */
    public static function answerProblems(YakTask $head, array $answers): array
    {
        $questions = collect($head->pendingClarificationQuestions())->keyBy(fn (ClarificationQuestion $question): string => $question->id);

        if ($questions->isEmpty()) {
            return [];
        }

        $problems = [];
        $answered = 0;

        foreach ($answers as $id => $answer) {
            $question = $questions->get($id);

            if ($question === null) {
                $problems['answers'] = 'An answer does not match any question.';

                continue;
            }

            $choices = array_values((array) ($answer['choices'] ?? []));

            if (array_diff($choices, $question->labels()) !== []) {
                $problems["answers.{$id}"] = 'Pick one of the listed options.';
            }

            if (! $question->multiSelect && count($choices) > 1) {
                $problems["answers.{$id}"] = 'Pick only one option.';
            }

            if ($choices !== [] || trim((string) ($answer['other'] ?? '')) !== '') {
                $answered++;
            }
        }

        if ($answered === 0) {
            $problems['answers'] = 'Answer at least one question.';
        }

        return $problems;
    }

    /**
     * "Let Claude decide": the person answers nothing and tells a waiting Claude to choose.
     */
    public function wantsClaudeToDecide(): bool
    {
        return $this->boolean('decide');
    }

    /**
     * "Cancel questions": the person closes the questions without answering them.
     */
    public function wantsToCancel(): bool
    {
        return $this->boolean('cancel');
    }

    /**
     * The task in the conversation that is waiting on answers.
     */
    public function head(): YakTask
    {
        /** @var YakTask $task */
        $task = $this->route('task');

        return $task->conversation()->last() ?? $task;
    }

    /**
     * Answers with blank entries removed, as the submitter stores them.
     *
     * @return array<string, array{choices: list<string>, other: string|null}>
     */
    public function answers(): array
    {
        return collect((array) ($this->validated('answers') ?? []))
            ->map(fn (array $answer): array => [
                'choices' => array_values((array) ($answer['choices'] ?? [])),
                'other' => trim((string) ($answer['other'] ?? '')) !== '' ? trim((string) $answer['other']) : null,
            ])
            ->filter(fn (array $answer): bool => $answer['choices'] !== [] || $answer['other'] !== null)
            ->all();
    }
}
