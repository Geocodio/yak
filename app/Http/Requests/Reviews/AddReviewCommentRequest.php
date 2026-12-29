<?php

namespace App\Http\Requests\Reviews;

class AddReviewCommentRequest extends ReviewPlaceRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:20000'],
            'place' => ['required', 'string', 'max:1000', 'regex:' . self::PLACE],
            'quote' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
