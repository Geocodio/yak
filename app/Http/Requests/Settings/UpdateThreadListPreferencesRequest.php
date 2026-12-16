<?php

namespace App\Http\Requests\Settings;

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
            'grouping' => ['sometimes', Rule::in(['state', 'date'])],
            'collapsed' => ['sometimes', 'array', 'max:64'],
            'collapsed.*' => ['string', 'max:64'],
        ];
    }
}
