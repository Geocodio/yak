<?php

namespace App\Http\Requests\Settings;

use App\Enums\LookFont;
use App\Enums\LookMode;
use App\Enums\ThemePreset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Writing a look is strict: an unknown part or value is refused by name.
 */
class UpdateLookRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'theme' => ['sometimes', 'required', Rule::enum(ThemePreset::class)],
            'font' => ['sometimes', 'required', Rule::enum(LookFont::class)],
            'mode' => ['sometimes', 'required', Rule::enum(LookMode::class)],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->post()), [...array_keys($this->rules()), '_method', '_token']) as $key) {
                $validator->errors()->add((string) $key, "A look has no part called {$key}.");
            }
        }];
    }
}
