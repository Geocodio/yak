<?php

namespace App\Http\Requests\Threads;

use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Merge all sends the head commit, for each open pull request it merges, the page showed (`heads`, keyed by row id).
 */
class MergeAllPullRequestsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'heads' => ['required', 'array', 'min:1', 'max:50'],
            'heads.*' => ['required', 'string', 'regex:/^[0-9a-f]{7,64}$/i'],
            'method' => ['nullable', Rule::in(RepositoryMergeSettings::METHODS)],
            'keep_open' => ['nullable', 'boolean'],
        ];
    }

    /** Whether the person wants the thread open after the merge; null when they did not say. */
    public function keepsOpen(): ?bool
    {
        return $this->validated('keep_open') === null ? null : $this->boolean('keep_open');
    }
}
