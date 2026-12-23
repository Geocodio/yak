<?php

namespace App\Http\Requests\Settings;

use App\Support\ThreadListOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateThreadListPreferencesRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'grouping' => ['sometimes', Rule::in(ThreadListOptions::GROUPINGS)],
            'collapsed' => ['sometimes', 'array', 'max:200'],
            // A folded group of a repository carries its whole name.
            'collapsed.*' => ['string', 'max:255'],
            ...ThreadListOptions::arrangementRules(),
        ];
    }
}
