<?php

namespace App\Http\Requests\Threads\Reviews;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

class AnswerReviewQuestionsRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'answers' => ['required', 'array', 'max:12'],
            'answers.*.choices' => ['present', 'array', 'max:4'],
            'answers.*.choices.*' => ['string', 'max:80'],
            'answers.*.other' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
