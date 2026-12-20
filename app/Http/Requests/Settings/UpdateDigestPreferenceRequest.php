<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDigestPreferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'is_enabled' => ['required', 'boolean'],
            'send_at' => ['required', 'date_format:H:i'],
            'timezone' => ['nullable', 'timezone:all'],
            'channel' => ['required', Rule::in(['yak', 'slack', 'email'])],
        ];
    }
}
