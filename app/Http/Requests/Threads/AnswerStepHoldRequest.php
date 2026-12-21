<?php

namespace App\Http\Requests\Threads;

use App\Enums\StepHoldAnswer;
use App\Models\StepHold;
use App\Models\Thread;
use App\Services\Threads\Holds\HoldAnswerers;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AnswerStepHoldRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');
        $hold = $this->route('hold');

        abort_unless($thread instanceof Thread && $hold instanceof StepHold && $hold->thread_id === $thread->id && Gate::allows('view', $thread), 404);

        return HoldAnswerers::canAnswer($thread, $this->user() ?? abort(401));
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'answer' => ['required', Rule::in([StepHoldAnswer::AllowOnce->value, StepHoldAnswer::AllowSimilar->value, StepHoldAnswer::DontAllow->value])],
            'hold_ids' => ['required', 'array', 'min:1', 'max:100'],
            'hold_ids.*' => ['string', 'max:40'],
            'scope' => ['required_if:answer,allow_similar', 'nullable', 'string', 'max:200', 'not_regex:/[\r\n\x{2028}\x{2029}]/u'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $scope = $this->input('scope');

            if ($this->input('answer') === StepHoldAnswer::AllowSimilar->value && is_string($scope) && trim(Str::replaceEnd('.', '', trim($scope))) === '') {
                $validator->errors()->add('scope', 'Describe what to allow.');
            }

            $hold = $this->route('hold');
            $kind = $hold instanceof StepHold ? $hold->kind : null;

            if ($kind !== null && ! $kind->canBeAnswered()) {
                $validator->errors()->add('answer', 'This step cannot be answered.');
            } elseif ($kind !== null && $this->input('answer') === StepHoldAnswer::AllowSimilar->value && ! $kind->allowsSimilar()) {
                $validator->errors()->add('answer', 'Similar steps cannot be allowed here.');
            }
        }];
    }

    public function answer(): StepHoldAnswer
    {
        return StepHoldAnswer::from((string) $this->validated('answer'));
    }

    /**
     * The ids of the open steps the card showed, which the answer covers.
     *
     * @return list<string>
     */
    public function holdIds(): array
    {
        return array_values(array_map(strval(...), (array) $this->validated('hold_ids')));
    }

    public function scope(): ?string
    {
        $scope = $this->validated('scope');

        return is_string($scope) ? trim($scope) : null;
    }
}
