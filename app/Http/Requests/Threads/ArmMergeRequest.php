<?php

namespace App\Http\Requests\Threads;

use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Arming a merge sends the head commit the page showed: Yak merges that commit once its checks pass, and nothing pushed
 * after it.
 */
class ArmMergeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'head_sha' => ['required', 'string', 'regex:/^[0-9a-f]{7,64}$/i'],
            'method' => ['nullable', Rule::in(RepositoryMergeSettings::METHODS)],
            'tells_only' => ['sometimes', 'boolean'],
        ];
    }
}
