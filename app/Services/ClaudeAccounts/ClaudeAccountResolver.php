<?php

namespace App\Services\ClaudeAccounts;

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\ClaudeAccountWork;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\User;
use App\Models\UserRepositorySetting;
use Illuminate\Support\Collection;

class ClaudeAccountResolver
{
    /** @var array{accounts: Collection<int, ClaudeAccount>, settings: Collection<string, UserRepositorySetting>, routes: Collection<string, int>}|null  rows read once by `preloaded` */
    private ?array $rows = null;

    /** @var array<int, ClaudeAccount> by account, kept only by a `preloaded` resolver: looking up a stand-in reads its usage */
    private array $standIns = [];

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
            'routes' => ClaudeAccountRoute::query()->whereIn('repo', [...$repos, ClaudeAccountRoute::ALL_REPOSITORIES])->get()->mapWithKeys(fn (ClaudeAccountRoute $route): array => ["{$route->repo} {$route->work->value}" => $route->claude_account_id]),
        ];

        return $resolver;
    }

    /**
     * Pick the account and model for a new thread. Order: the chosen account
     * (the starter's own or a system account), the starter's repository
     * setting, the starter's default, a shared account. Unusable candidates
     * are skipped, and another person's account is never used, also when work
     * of the team in the repository runs on it.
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
            $account = $this->sharedAccountFor($repo);
        }

        // Work that no person picked an account for moves with the team's. A pick and a person's own never do.
        if ($account !== null && ($starter === null || ($account->isSystem() && $account->id !== $chosenAccountId && $account->id !== $setting?->claude_account_id))) {
            $account = $this->teamStandIn($account);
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
     * The account of a person's conversation with Yak: the one they picked, else the shared one or its cover. A picked account that
     * is at its limit or needs a new secret is returned as it is, so the conversation says so and never moves by itself.
     */
    public function forConversation(User $person): ?ClaudeAccount
    {
        $picked = $person->ask_claude_account_id === null ? null : $this->find($person->ask_claude_account_id);

        if ($picked?->isVisibleTo($person) === true) {
            return $picked;
        }

        $shared = $this->sharedAccountFor(ClaudeAccountRoute::ALL_REPOSITORIES);

        return $shared === null ? null : $this->teamStandIn($shared);
    }

    /**
     * The account and model of a thread Yak opens by itself. It keeps the routed account when that account needs a
     * new secret, so the thread says what is wrong and waits instead of moving to another account.
     */
    public function forObservation(string $repo): ResolvedAccount
    {
        $routed = $this->routedAccountFor($repo, ClaudeAccountWork::Observations);
        $account = $routed === null ? null : $this->teamStandIn($routed, isObservation: true);

        return new ResolvedAccount($account, $account->default_model ?? (string) config('yak.default_model'), $account?->default_effort);
    }

    /**
     * The account that covers this one, for a new thread. A person's own account takes no threads, except the ones Yak
     * opens by itself when an admin made it the fallback.
     */
    private function teamStandIn(ClaudeAccount $account, bool $isObservation = false): ClaudeAccount
    {
        $standIn = $this->standIns[$account->id] ?? $account->standIn();

        if ($this->rows !== null) {
            $this->standIns[$account->id] = $standIn;
        }

        return $standIn->isSystem() || ($isObservation && $standIn->is_fallback) ? $standIn : $account;
    }

    /**
     * The account an admin routed this work to: the route of the repository, the one of all repositories, else the
     * shared default, or any shared account that works when none is the default. It can be out of order: work stops then, and never moves to another account by itself.
     */
    public function routedAccountFor(string $repo, ClaudeAccountWork $work): ?ClaudeAccount
    {
        return $this->routeOf($repo, $work)
            ?? $this->routeOf(ClaudeAccountRoute::ALL_REPOSITORIES, $work)
            ?? $this->defaultOf(null)
            ?? $this->anySharedAccount();
    }

    /**
     * A shared account that works, for people without their own: the one this very repository routes its observations to,
     * the shared default, or any other. The route of all repositories does not count, because "Your threads" has its own.
     */
    public function sharedAccountFor(string $repo): ?ClaudeAccount
    {
        $candidates = [$repo === ClaudeAccountRoute::ALL_REPOSITORIES ? null : $this->routeOf($repo, ClaudeAccountWork::Observations), $this->defaultOf(null)];

        foreach ($candidates as $candidate) {
            if ($candidate?->isSystem() && $candidate->isUsable()) {
                return $candidate;
            }
        }

        return $this->anySharedAccount();
    }

    private function anySharedAccount(): ?ClaudeAccount
    {
        $accounts = $this->rows === null ? ClaudeAccount::query()->whereNull('owner_user_id')->orderBy('id')->get() : $this->rows['accounts'];

        return $accounts->first(fn (ClaudeAccount $account): bool => $account->isSystem() && $account->isUsable());
    }

    private function routeOf(string $repo, ClaudeAccountWork $work): ?ClaudeAccount
    {
        return $this->rows === null
            ? ClaudeAccountRoute::query()->where('repo', $repo)->where('work', $work)->first()?->claudeAccount
            : $this->rows['accounts']->get($this->rows['routes']->get("{$repo} {$work->value}") ?? 0);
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
