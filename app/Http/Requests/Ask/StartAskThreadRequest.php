<?php

namespace App\Http\Requests\Ask;

use App\Enums\ThreadVisibility;
use App\Models\Repository;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A thread that starts from the conversation, with the exact text its readers will see.
 */
class StartAskThreadRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // The same key for a second try, so a lost answer never starts the thread twice.
            'send_key' => ['required', 'uuid'],
            'message_id' => ['nullable', 'integer'],
            // False for work that starts at once from the palette, where the title is only the start of the text.
            'has_seen_title' => ['boolean'],
            'title' => ['required', 'string', 'max:120'],
            'repo' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (Repository::findBySlugOrAlias((string) $value)?->is_active !== true) {
                    $fail('Pick a repository that you can open.');
                }
            }],
            'visibility' => ['nullable', Rule::enum(ThreadVisibility::class)],
            // Pictures of the conversation that go along. The page sends a drawing as it looks there, because the server cannot paint one.
            'pictures' => ['array', 'max:8'],
            'pictures.*' => ['integer', 'distinct'],
            'drawings' => ['array'],
            'drawings.*' => ['image', 'mimes:png', 'max:4096'],
            'mode' => ['required', 'in:fix,research'],
            'description' => ['required', 'string', 'min:3', 'max:10000'],
        ];
    }
}
