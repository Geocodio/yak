<?php

namespace App\Http\Requests\Settings;

use App\Models\ClaudeAccount;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Chooses the Claude account, a shared one or the admin's own, that takes team work while another waits for its limit, or none.
 */
class SaveFallbackAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('routeTeamWork', ClaudeAccount::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'account_id' => ['present', 'nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                $account = ClaudeAccount::query()->checked()->find((int) $value);

                if ($account === null || ! $account->isVisibleTo($this->user())) {
                    $fail('Pick one of your own accounts or a shared account.');
                } elseif (! $account->isUsable()) {
                    $fail("{$account->name} can't be the fallback: it needs a new secret. Replace the secret, then pick it again.");
                }
            }],
        ];
    }
}
