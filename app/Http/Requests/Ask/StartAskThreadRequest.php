<?php

namespace App\Http\Requests\Ask;

use App\Models\Repository;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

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
            'title' => ['required', 'string', 'max:120'],
            'repo' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (Repository::findBySlugOrAlias((string) $value)?->is_active !== true) {
                    $fail('Pick a repository that you can open.');
                }
            }],
            'mode' => ['required', 'in:fix,research'],
            'description' => ['required', 'string', 'min:3', 'max:10000'],
        ];
    }
}
