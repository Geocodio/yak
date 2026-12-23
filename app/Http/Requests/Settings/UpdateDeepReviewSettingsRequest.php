<?php

namespace App\Http\Requests\Settings;

use App\Models\Repository;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The deep review values of every repository, for a Yak admin, or the overrides of one, for whoever manages that repository.
 */
class UpdateDeepReviewSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        $repository = $this->route('repository');

        return $repository instanceof Repository ? $user?->can('manageRepository', $repository) === true : $user?->isAdmin() === true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'large_change_lines' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'max_account_usage' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'risk_trigger' => ['sometimes', 'boolean'],
            'specialists' => ['sometimes', 'array'],
            'specialists.*' => ['array'],
            'specialists.*.model' => ['sometimes', 'string', ClaudeModelCatalog::rule()],
            'specialists.*.runs' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'specialists.*.repeat_on_critical' => ['sometimes', 'boolean'],
            'specialists.*.enabled' => ['sometimes', 'boolean'],
        ];
    }
}
