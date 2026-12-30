<?php

namespace App\Http\Resources;

use App\Enums\ClaudeAccountKind;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\ClaudeAccounts\UsageHistory;

/**
 * What an account picker needs: the accounts a person may start a thread on
 * (their own plus Yak accounts, checked ones only), and per repository the
 * account and model Yak would pick for them without a choice, plus the
 * person's configured repository default when that account is unusable. A
 * thread without a repository has its entry under the workspace slug.
 */
final class AccountPickerData
{
    /**
     * @return array{
     *     accounts: list<array{id: int, name: string, kind: string, icon: string, color: string, isSystem: bool, isDefault: bool, defaultModel: ?string, defaultEffort: ?string, usable: bool, status: string, fiveHour: ?array{percent: int, resetsAt: string}, weekly: ?array{percent: int, resetsAt: string}}>,
     *     defaultsByRepo: array<string, array{accountId: int|null, brokenDefaultAccountId: int|null, model: string|null, effort: string|null}>,
     *     models: list<array{family: string, latest: array{value: string, label: string, description: string, efforts: list<string>}, older: list<array{value: string, label: string, efforts: list<string>}>}>,
     * }
     */
    public static function forUser(?User $user): array
    {
        $rows = ClaudeAccount::query()
            ->checked()
            ->where(fn ($query) => $query->whereNull('owner_user_id')->when($user !== null, fn ($inner) => $inner->orWhere('owner_user_id', $user?->id)))
            ->orderBy('name')
            ->get();
        $metered = $rows->filter(fn (ClaudeAccount $account): bool => $account->kind !== ClaudeAccountKind::ApiKey);
        $meters = app(UsageHistory::class)->currentMeters(array_values($metered->map(fn (ClaudeAccount $account): int => $account->id)->all()));

        $accounts = array_values($rows
            ->map(fn (ClaudeAccount $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'kind' => $account->kind->value,
                'icon' => $account->icon->value,
                'color' => $account->color->value,
                'isSystem' => $account->isSystem(),
                'isDefault' => $account->is_default,
                'defaultModel' => $account->default_model, 'defaultEffort' => $account->default_effort,
                'usable' => $account->isUsable(),
                'status' => $account->status->value,
                'fiveHour' => self::meter($meters[$account->id]['fiveHour'] ?? null),
                'weekly' => self::meter($meters[$account->id]['weekly'] ?? null),
            ])
            ->all());

        $configuredDefaults = $user === null ? collect() : UserRepositorySetting::query()->where('user_id', $user->id)->whereNotNull('claude_account_id')->pluck('claude_account_id', 'repo');

        $configuredAccounts = ClaudeAccount::query()->whereKey($configuredDefaults->unique()->values())->get()->keyBy('id');
        $slugs = Repository::selectable()->where('is_active', true)->orderBy('slug')->pluck('slug')->push(Repository::WORKSPACE_SLUG);
        $resolver = app(ClaudeAccountResolver::class)->preloaded(collect($user === null ? [] : [$user->id]), $slugs);

        $defaultsByRepo = $slugs
            ->mapWithKeys(function (string $slug) use ($resolver, $user, $configuredDefaults, $configuredAccounts): array {
                $resolved = $resolver->forNewThread($user, $slug, null, null);
                $configured = $configuredAccounts->get((int) $configuredDefaults->get($slug));
                $isBroken = $configured !== null && ! $configured->isUsable() && ($configured->isSystem() || $configured->owner_user_id === $user?->id);

                return [$slug => ['accountId' => $resolved->account?->id, 'brokenDefaultAccountId' => $isBroken ? $configured->id : null, 'model' => $resolved->model, 'effort' => $resolved->effort]];
            })
            ->all();

        return ['accounts' => $accounts, 'defaultsByRepo' => $defaultsByRepo, 'models' => app(ClaudeModelCatalog::class)->families()];
    }

    /**
     * @param  array{percent: int, resetsAt: string, status: string, recordedAt: string, isReset: bool}|null  $meter
     * @return array{percent: int, resetsAt: string}|null
     */
    private static function meter(?array $meter): ?array
    {
        return $meter === null ? null : ['percent' => $meter['percent'], 'resetsAt' => $meter['resetsAt']];
    }
}
