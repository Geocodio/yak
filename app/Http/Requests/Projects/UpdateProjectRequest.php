<?php

namespace App\Http\Requests\Projects;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'instructions' => [$this->has('name') ? 'exclude' : 'present', 'nullable', 'string', 'max:10000'],
            // When the text that the person edited was written; empty when there was none.
            'changed_at' => ['nullable', 'string', 'max:40'],
        ];
    }

    public function changedAt(): ?string
    {
        return $this->string('changed_at')->toString() ?: null;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.required' => 'Give the project a name.', 'instructions.max' => 'The instructions have 10,000 characters at most. Put longer text in a file.'];
    }
}
