<?php

namespace App\Http\Requests\Ask;

use App\Enums\ThreadVisibility;
use App\Models\Repository;
use App\Models\TaskAttachment;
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
            // Files that no question has yet, of work that goes to a thread at once.
            ...TaskAttachment::rules(),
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
            // Their labels in the description. A page from before this field numbers them from 1.
            'picture_refs' => ['array', 'max:8'],
            'picture_refs.*' => ['string', 'max:24', 'regex:' . TaskAttachment::REFERENCE_PATTERN],
            // Files of the conversation that go along, with their labels.
            'files' => ['array', 'max:' . (int) config('yak.attachments.max_files')],
            'files.*' => ['integer', 'distinct'],
            'file_refs' => ['array', 'max:' . (int) config('yak.attachments.max_files')],
            'file_refs.*' => ['string', 'max:24', 'regex:' . TaskAttachment::REFERENCE_PATTERN],
            'drawings' => ['array'],
            'drawings.*' => ['image', 'mimes:png', 'max:4096'],
            'mode' => ['required', 'in:fix,research'],
            'description' => ['required', 'string', 'min:3', 'max:10000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return TaskAttachment::messages();
    }
}
