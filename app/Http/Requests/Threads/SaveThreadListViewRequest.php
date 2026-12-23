<?php

namespace App\Http\Requests\Threads;

use App\Enums\ThreadListFilter;
use App\Support\ThreadListOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new sidebar view, or the parts of one that change. On an update every field is optional.
 */
class SaveThreadListViewRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $presence = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'max:60'],
            'filter' => [$presence, Rule::enum(ThreadListFilter::class)],
            'sources' => ['sometimes', 'array', 'max:50'],
            'sources.*' => ['string', 'max:64'],
            'starters' => ['sometimes', 'array', 'max:50'],
            'starters.*' => ['string', 'max:255'],
            'repos' => ['sometimes', 'array', 'max:50'],
            'repos.*' => ['string', 'max:255'],
            'grouping' => ['sometimes', 'nullable', Rule::in(ThreadListOptions::GROUPINGS)],
            'options' => ['sometimes', 'array'],
            ...ThreadListOptions::filterRules(),
            ...ThreadListOptions::arrangementRules('options.'),
            'is_shared' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The validated fields as model attributes, with the filter lists stored as plain lists.
     *
     * @return array<string, mixed>
     */
    public function viewAttributes(): array
    {
        $validated = $this->validated();

        foreach (['sources', 'starters', 'repos'] as $key) {
            if (array_key_exists($key, $validated)) {
                $validated[$key] = array_values(array_unique($validated[$key]));
            }
        }

        return $validated;
    }
}
