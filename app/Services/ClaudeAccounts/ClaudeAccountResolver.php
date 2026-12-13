<?php

namespace App\Services\ClaudeAccounts;

use App\DataTransferObjects\ResolvedAccount;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use Illuminate\Support\Collection;

class ClaudeAccountResolver
{
    /** @var array{accounts: Collection<int, ClaudeAccount>, settings: Collection<string, UserRepositorySetting>, unattended: Collection<string, int|null>}|null  rows read once by `preloaded` */
    private ?array $rows = null;

    /**
     * A resolver that answers from rows read once, for a page that resolves the accounts of many people and repositories.
     *
     * @param  Collection<int, int>  $starterIds
     * @param  Collection<int, string>  $repos
     */
    public function preloaded(Collection $starterIds, Collection $repos): self
    {
        $resolver = new self;
        $resolver->rows = [
            'accounts' => ClaudeAccount::query()->orderBy('id')->get()->keyBy('id'),
            'settings' => UserRepositorySetting::query()->whereIn('user_id', $starterIds)->whereIn('repo', $repos)->get()->keyBy(fn (UserRepositorySetting $setting): string => "{$setting->user_id} {$setting->repo}"),
            'unattended' => Repository::query()->whereIn('slug', $repos)->pluck('unattended_claude_account_id', 'slug'),
        ];

        return $resolver;
    }

    /**
     * Pick the account and model for a new thread. Order: the chosen account
     * (the starter's own or a system account), the starter's repository
     * setting, the starter's default, the repository's unattended account,
     * the global system account. Unusable candidates are skipped, and
     * another person's account is never used.
     */
    public function forNewThread(?User $starter, string $repo, ?int $chosenAccountId, ?string $chosenModel, ?string $chosenEffort = null): ResolvedAccount
    {
        $setting = $starter === null ? null : $this->settingOf($starter, $repo);

        $account = null;

        if ($chosenAccountId !== null) {
            $candidate = $this->find($chosenAccountId);
            if ($candidate !== null && $candidate->isUsable() && ($candidate->isSystem() || $candidate->owner_user_id === $starter?->id)) {
                $account = $candidate;
            }
        }

        if ($account === null && $setting?->claude_account_id !== null) {
            $candidate = $this->usableOwnedBy($starter, $setting->claude_account_id);
            if ($candidate !== null) {
                $account = $candidate;
            }
        }

        if ($account === null && $starter !== null) {
            $default = $this->defaultOf($starter->id);
            $account = $default?->isUsable() ? $default : null;
        }

        if ($account === null) {
            $account = $this->systemAccountFor($repo);
        }

        $accountModel = $account === null ? null : $account->default_model;
        $settingModel = $account !== null && $account->id === $setting?->claude_account_id ? $setting->model : null;
        $model = $chosenModel ?? $settingModel ?? $accountModel ?? (string) config('yak.default_model');

        $accountEffort = $account === null ? null : $account->default_effort;
        $settingEffort = $account !== null && $account->id === $setting?->claude_account_id ? $setting->effort : null;
        $effort = $chosenEffort ?? $settingEffort ?? $accountEffort;

        return new ResolvedAccount($account, $model, $effort);
    }

    /**
     * Whether a thread of this person runs on a personal account, by the same order as {@see forNewThread()}. An
     * account that can not be used right now counts too: it is the one that was meant.
     */
    public function isPersonal(?User $starter, string $repo, ?int $chosenAccountId): bool
    {
        $accountId = $chosenAccountId ?? ($starter === null ? null : $this->settingOf($starter, $repo)?->claude_account_id);
        $account = $accountId !== null ? $this->find($accountId) : ($starter === null ? null : $this->defaultOf($starter->id));

        return $account !== null && ! $account->isSystem();
    }

    /**
     * The repository's unattended account, else the global system account.
     */
    public function systemAccountFor(string $repo): ?ClaudeAccount
    {
        $unattended = $this->rows === null
            ? Repository::query()->where('slug', $repo)->first()?->unattendedClaudeAccount
            : $this->rows['accounts']->get($this->rows['unattended']->get($repo) ?? 0);
        if ($unattended?->isUsable()) {
            return $unattended;
        }

        $global = $this->defaultOf(null);

        return $global?->isUsable() ? $global : null;
    }

    private function usableOwnedBy(?User $starter, int $accountId): ?ClaudeAccount
    {
        $candidate = $this->find($accountId);

        return $candidate !== null && $candidate->isUsable() && ($candidate->isSystem() || $candidate->owner_user_id === $starter?->id)
            ? $candidate : null;
    }

    private function settingOf(User $starter, string $repo): ?UserRepositorySetting
    {
        return $this->rows === null
            ? UserRepositorySetting::query()->where('user_id', $starter->id)->where('repo', $repo)->first()
            : $this->rows['settings']->get("{$starter->id} {$repo}");
    }

    private function find(int $accountId): ?ClaudeAccount
    {
        return $this->rows === null ? ClaudeAccount::query()->find($accountId) : $this->rows['accounts']->get($accountId);
    }

    /**
     * The default account of a person, or the global system account when the owner is null.
     */
    private function defaultOf(?int $ownerId): ?ClaudeAccount
    {
        return $this->rows === null
            ? ClaudeAccount::query()->where('owner_user_id', $ownerId)->where('is_default', true)->first()
            : $this->rows['accounts']->first(fn (ClaudeAccount $account): bool => $account->owner_user_id === $ownerId && $account->is_default);
    }
}
