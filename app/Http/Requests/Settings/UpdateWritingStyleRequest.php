<?php

namespace App\Http\Requests\Settings;

use App\Enums\WritingStyle;
use App\Models\User;
use App\Services\Settings\WritingStyles;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWritingStyleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $isCustom = $this->input('style') === WritingStyle::Custom->value;

        return [
            'style' => ['required', Rule::enum(WritingStyle::class)],
            // The name of one's own style is kept under a built-in one, but checked only when it is used.
            'name' => $isCustom ? ['required', 'string', 'regex:' . WritingStyles::NAME_PATTERN, function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && in_array(mb_strtolower($value), WritingStyles::TAKEN_NAMES, true)) {
                    $fail('Claude Code already has a style with this name. Pick another one.');
                }
            }] : ['nullable', 'string', 'max:255'],
            'text' => [Rule::requiredIf($isCustom), 'nullable', 'string', 'max:' . WritingStyles::MAX_LENGTH],
            'editedAt' => ['present', 'nullable', 'string'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name')]);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Give your style a name.',
            'name.regex' => 'Use up to 40 letters, digits, spaces, dots, dashes or underscores, starting with a letter or digit.',
            'text.required' => 'Write your style, or import it.',
            'text.max' => 'This style is too long. It can hold ' . number_format(WritingStyles::MAX_LENGTH) . ' characters.',
        ];
    }

    /**
     * A save from a page that shows an older version would silently undo the newer one.
     *
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var User $user */
                $user = $this->user();

                if ($this->input('editedAt') !== app(WritingStyles::class)->of($user)['editedAt']) {
                    $validator->errors()->add('text', 'Your style was changed since you opened it. Copy your text, then reload the page.');
                }
            },
        ];
    }
}
