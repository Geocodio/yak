<?php

namespace App\Http\Requests\Threads;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Marking a pull request reviewed takes no input; the person must have a linked GitHub login.
 */
class MarkPullRequestReviewedRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
