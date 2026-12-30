<?php

namespace App\Http\Requests\Reviews;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitReviewRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'event' => ['required', Rule::in(['COMMENT', 'APPROVE', 'REQUEST_CHANGES'])],
            'message' => ['nullable', 'string', 'max:60000'],
            'head_sha' => ['required', 'string', 'regex:/^[0-9a-f]{7,64}$/i'],
        ];
    }
}
