<?php

namespace App\Http\Requests\Threads;

use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Merging sends the head commit the page showed, so Yak merges only what the person saw. `bypass` is a separate
 * explicit flag; the job only honours it when GitHub says the person may skip the rules. `force` merges past Yak's own failing-check rule on a base with no required checks, and past nothing GitHub enforces.
 */
class MergePullRequestRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'head_sha' => ['required', 'string', 'regex:/^[0-9a-f]{7,64}$/i'],
            'method' => ['nullable', Rule::in(RepositoryMergeSettings::METHODS)],
            'bypass' => ['nullable', 'boolean'],
            'force' => ['nullable', 'boolean'],
            'keep_open' => ['nullable', 'boolean'],
        ];
    }

    /** Whether the person wants the thread open after the merge; null when they did not say. */
    public function keepsOpen(): ?bool
    {
        return $this->validated('keep_open') === null ? null : $this->boolean('keep_open');
    }
}
