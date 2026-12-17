<?php

namespace App\Http\Requests\Threads;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The GitHub logins to ask for a review.
 */
class RequestPullRequestReviewRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reviewers' => ['required', 'array', 'min:1', 'max:15'],
            'reviewers.*' => ['required', 'string', 'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/'],
        ];
    }
}
