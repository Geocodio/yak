<?php

namespace App\Http\Requests\Reviews;

use App\Services\Reviews\ReviewPlace;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One comment of a review. `is_kept` says that the diff on screen is not the one of the whole pull request, so its line
 * number means nothing to GitHub.
 */
class SaveReviewCommentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'place' => ['required', 'string', 'max:2000', 'regex:' . ReviewPlace::PATTERN],
            'start_line' => ['nullable', 'integer', 'min:1'],
            'head_sha' => ['nullable', 'string', 'regex:/^[0-9a-f]{7,64}$/i'],
            'body' => ['required', 'string', 'max:60000'],
            'quote' => ['nullable', 'string', 'max:5000'],
            'is_kept' => ['nullable', 'boolean'],
        ];
    }
}
