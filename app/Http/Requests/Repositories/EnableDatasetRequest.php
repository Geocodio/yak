<?php

namespace App\Http\Requests\Repositories;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What the admin saw when they said yes: the login names and the size of the data.
 */
class EnableDatasetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'secret_names' => ['present', 'array', 'max:10'],
            // A login name, or the S3 store with its prefix of at most 500 characters.
            'secret_names.*' => ['string', 'max:520'],
            'size_gb' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
