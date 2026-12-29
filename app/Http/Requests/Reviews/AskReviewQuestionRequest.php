<?php

namespace App\Http\Requests\Reviews;

class AskReviewQuestionRequest extends ReviewPlaceRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:4000'],
            'place' => ['required', 'string', 'max:600', 'regex:' . self::PLACE],
            'quote' => ['nullable', 'string', 'max:2000'],
            'instead_of' => ['nullable', 'integer'],
            'send_key' => ['required', 'string', 'max:36'],
        ];
    }
}
