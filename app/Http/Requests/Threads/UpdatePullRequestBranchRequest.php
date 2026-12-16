<?php

namespace App\Http\Requests\Threads;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Updating the branch names the head commit the page showed; GitHub refuses when the head moved.
 */
class UpdatePullRequestBranchRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['head_sha' => ['required', 'string', 'regex:/^[0-9a-f]{7,64}$/i']];
    }
}
