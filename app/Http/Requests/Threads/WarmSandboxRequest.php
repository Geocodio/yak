<?php

namespace App\Http\Requests\Threads;

use App\Models\Repository;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The repository a person is typing a new thread for. Anyone who may start a thread may warm a sandbox for it. */
class WarmSandboxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'repo' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if (Repository::findBySlugOrAlias((string) $value)?->is_active !== true) {
                    $fail('The selected repo is invalid.');
                }
            }],
            // One open composer; several tabs of a person share a sandbox and each holds it on its own.
            'holder' => ['required', 'string', 'max:64'],
        ];
    }

    public function repository(): Repository
    {
        return Repository::findBySlugOrAlias((string) $this->validated('repo')) ?? abort(422);
    }
}
