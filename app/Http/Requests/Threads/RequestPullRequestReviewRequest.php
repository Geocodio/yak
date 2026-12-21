<?php

namespace App\Http\Requests\Threads;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The GitHub logins to ask for a review, and those whose request is taken back.
 */
class RequestPullRequestReviewRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reviewers' => ['required_without:removed', 'array', 'max:15'],
            'reviewers.*' => ['required', 'string', 'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/'],
            'removed' => ['required_without:reviewers', 'array', 'max:15'],
            'removed.*' => ['required', 'string', 'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/'],
        ];
    }
}
