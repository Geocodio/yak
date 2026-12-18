<?php

namespace App\Http\Requests\Settings;

use App\Enums\ThreadVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDefaultThreadVisibilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'defaultThreadVisibility' => ['required', Rule::enum(ThreadVisibility::class)],
        ];
    }
}
