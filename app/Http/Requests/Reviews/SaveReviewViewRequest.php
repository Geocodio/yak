<?php

namespace App\Http\Requests\Reviews;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveReviewViewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'view' => ['required', Rule::in(['for-me', 'self', 'nobody', 'others', 'reviewed', 'all'])],
            'filters' => ['present', 'array:repo,author,state,yak'],
            'filters.*' => ['array', 'max:50'],
            'filters.*.*' => ['string', 'max:200'],
            'group' => ['required', Rule::in(['step', 'repo', 'author', 'issue', 'none'])],
            'order' => ['required', Rule::in(['oldest', 'newest', 'updated'])],
        ];
    }

    /**
     * @return array{name: string, view: string, filters: array<string, list<string>>, group: string, order: string}
     */
    public function viewAttributes(): array
    {
        /** @var array{name: string, view: string, filters: array<string, list<string>>, group: string, order: string} */
        return [...$this->safe()->only(['name', 'view', 'group', 'order']), 'filters' => (array) $this->validated('filters')];
    }
}
