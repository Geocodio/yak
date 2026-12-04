<?php

namespace App\Http\Requests\Repositories;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RiskProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['generate'])],
        ];
    }
}
