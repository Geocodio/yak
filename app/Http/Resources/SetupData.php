<?php

namespace App\Http\Resources;

use App\Enums\ClaudeAccountStatus;
use App\Enums\DeviceKind;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;

/**
 * What is left to set up for one person: drives the setup bar and the Teleport
 * install steps.
 */
final class SetupData
{
    /**
     * @return array{
     *     hasOwnAccount: bool,
     *     brokenAccount: array{id: int, name: string}|null,
     *     hasDevice: bool,
     *     latestDeviceName: string|null,
     *     needsYakAccount: bool,
     *     hasLinkedGitHub: bool,
     *     opensPullRequestsAsYou: bool,
     *     installCommand: string,
     *     loginCommand: string,
     *     manualInstallCommands: list<string>,
     *     models: list<array{family: string, latest: array{value: string, label: string, description: string, efforts: list<string>}, older: list<array{value: string, label: string, efforts: list<string>}>}>,
     *     appName: string,
     * }
     */
    public static function for(User $user): array
    {
        $ownAccounts = ClaudeAccount::query()->where('owner_user_id', $user->id)->orderBy('name')->get();
        $brokenAccount = $ownAccounts->first(fn (ClaudeAccount $account): bool => ! $account->isUsable() && $account->status !== ClaudeAccountStatus::Checking);
        $latestDevice = Device::query()->active()->where('kind', DeviceKind::Computer)->where('user_id', $user->id)->latest()->first();
        $systemAccount = ClaudeAccount::globalSystemAccount();
        $instanceUrl = rtrim((string) config('app.url'), '/');

        return [
            'hasOwnAccount' => $ownAccounts->isNotEmpty(),
            'brokenAccount' => $brokenAccount === null ? null : ['id' => $brokenAccount->id, 'name' => $brokenAccount->name],
            'hasDevice' => $latestDevice !== null,
            'latestDeviceName' => $latestDevice?->name,
            'needsYakAccount' => $user->isAdmin() && ($systemAccount === null || ! $systemAccount->isUsable()),
            'hasLinkedGitHub' => $user->hasLinkedGitHub(),
            'opensPullRequestsAsYou' => $user->github_access_token !== null,
            'installCommand' => "curl -fsSL {$instanceUrl}/install | sh",
            'loginCommand' => "yak login --url {$instanceUrl}",
            'manualInstallCommands' => [
                'claude plugin marketplace add ' . config('yak.teleport.marketplace'),
                'claude plugin install yak@yak',
            ],
            'models' => app(ClaudeModelCatalog::class)->families(),
            'appName' => (string) config('app.name'),
        ];
    }
}
