<?php

namespace App\Http\Requests\Threads;

use App\Enums\EffortLevel;
use App\Enums\RepositoryRole;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreThreadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'repo' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (Repository::findBySlugOrAlias((string) $value)?->is_active !== true) {
                    $fail('The selected repo is invalid.');
                }
            }],
            'mode' => ['required', 'in:fix,research'],
            'repositories' => ['nullable', 'array', 'max:10'],
            'repositories.*.repo' => ['required', 'string', 'max:255', 'distinct', 'different:repo'],
            'repositories.*.role' => ['required', Rule::in([RepositoryRole::Changes->value, RepositoryRole::Context->value])],
            'description' => ['required', 'string', 'min:3', 'max:10000'],
            'claude_account_id' => ['nullable', 'integer'],
            'model' => ['nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['nullable', Rule::enum(EffortLevel::class)],
            ...TaskAttachment::rules(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $repository = Repository::findBySlugOrAlias((string) $this->input('repo'));

        if ($repository !== null) {
            $this->merge(['repo' => $repository->slug]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return TaskAttachment::messages();
    }
}
