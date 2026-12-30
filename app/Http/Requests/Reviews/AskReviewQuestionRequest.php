<?php

namespace App\Http\Requests\Reviews;

use App\Services\Reviews\ReviewPlace;

class AskReviewQuestionRequest extends ReviewPlaceRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:4000'],
            'place' => ['required', 'string', 'max:1000', 'regex:' . ReviewPlace::PATTERN],
            'quote' => ['nullable', 'string', 'max:60000'],
            'instead_of' => ['nullable', 'integer'],
            'send_key' => ['required', 'uuid'],
        ];
    }
}
