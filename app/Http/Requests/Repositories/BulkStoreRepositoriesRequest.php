<?php

namespace App\Http\Requests\Repositories;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The batch around the repositories being added. Each repository is validated on its own
 * by the controller, so one bad repository never blocks the others.
 */
class BulkStoreRepositoriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'repositories' => ['required', 'array', 'min:1', 'max:100'],
            'repositories.*' => ['array'],
            'thread' => ['nullable', 'string', 'max:64'],
            'apply_to_open_prs' => ['boolean'],
            'default_responsible_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['repositories.required' => 'Select at least one repository to add.', 'repositories.min' => 'Select at least one repository to add.'];
    }
}
