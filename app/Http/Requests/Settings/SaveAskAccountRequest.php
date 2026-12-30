<?php

namespace App\Http\Requests\Settings;

use App\Models\ClaudeAccount;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Picks the Claude account of the person's own conversation with Yak; null follows the shared account.
 */
class SaveAskAccountRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'account_id' => ['present', 'nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                /** @var User $person */
                $person = $this->user();
                $account = ClaudeAccount::query()->checked()->find((int) $value);

                if ($account?->isVisibleTo($person) !== true) {
                    $fail('Pick a shared account or one of your own.');
                } elseif (! $account->isUsable()) {
                    $fail("{$account->name} needs a new secret. Replace the secret, then pick it again.");
                }
            }],
        ];
    }
}
