<?php

namespace App\Http\Requests\Sandboxes;

use Illuminate\Foundation\Http\FormRequest;

class UpdateServerSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageYak') ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'accepts_threads' => ['required', 'boolean'],
            'awake_cap' => ['present', 'nullable', 'integer', 'between:1,100'],
            'review_cap' => ['present', 'nullable', 'integer', 'between:1,100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $limit = 'Choose a number from 1 to 100, or leave it empty.';

        return [
            'awake_cap.integer' => $limit,
            'awake_cap.between' => $limit,
            'review_cap.integer' => $limit,
            'review_cap.between' => $limit,
        ];
    }
}
