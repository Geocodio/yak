<?php

namespace App\Http\Resources;

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Support\Docs;

/**
 * The "Claude account" section of the repository page.
 *
 * @phpstan-import-type Routing from ClaudeAccountRoutesData
 */
final class RepositoryClaudeAccountData
{
    /**
     * @return array{
     *     accounts: list<array{id: int, name: string, kind: string, icon: string, color: string, isSystem: bool, isDefault: bool, defaultModel: ?string, defaultEffort: ?string, usable: bool, status: string, fiveHour: ?array{percent: int, resetsAt: string}, weekly: ?array{percent: int, resetsAt: string}}>,
     *     mySetting: array{accountId: int|null, model: string|null, effort: string|null},
     *     routing: Routing,
     *     globalSystemAccountId: int|null,
     *     models: list<array{family: string, latest: array{value: string, label: string, description: string, efforts: list<string>}, older: list<array{value: string, label: string, efforts: list<string>}>}>,
     *     docsUrl: string,
     * }
     */
    public static function forRepository(Repository $repository, User $user): array
    {
        $picker = AccountPickerData::forUser($user);

        $setting = UserRepositorySetting::query()
            ->where('user_id', $user->id)->where('repo', $repository->slug)->first();

        return [
            'accounts' => $picker['accounts'],
            'mySetting' => ['accountId' => $setting?->claude_account_id, 'model' => $setting?->model, 'effort' => $setting?->effort],
            'routing' => ClaudeAccountRoutesData::for($user, $repository),
            'globalSystemAccountId' => ClaudeAccount::globalSystemAccount()?->id,
            'models' => $picker['models'],
            'docsUrl' => Docs::url('accounts'),
        ];
    }
}
