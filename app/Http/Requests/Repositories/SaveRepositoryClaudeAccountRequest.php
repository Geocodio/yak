<?php

namespace App\Http\Requests\Repositories;

use App\Enums\EffortLevel;
use App\Models\ClaudeAccount;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveRepositoryClaudeAccountRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'claude_account_id' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                $account = ClaudeAccount::query()->checked()->find((int) $value);

                $allowed = $account !== null && $account->isUsable() && ($account->isSystem() || $account->owner_user_id === $this->user()?->id);

                if (! $allowed) {
                    $fail('Pick one of your own accounts or a Yak account that is working.');
                }
            }],
            'model' => ['nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['nullable', Rule::enum(EffortLevel::class)],
        ];
    }
}
