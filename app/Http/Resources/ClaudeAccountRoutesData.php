<?php

namespace App\Http\Resources;

use App\Actions\CoverSharedAccount;
use App\Enums\ClaudeAccountKind;
use App\Enums\ClaudeAccountWork;
use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\ClaudeAccounts\StoppedReviews;
use App\Services\ClaudeAccounts\UsageBreakdown;
use App\Services\ClaudeAccounts\UsageHistory;
use App\Services\Threads\RunawayGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Which Claude account runs which work, per repository. A person sees their own accounts and the shared ones with their
 * usage; another person's account only by its owner's name, and the fallback also by whether it can take work. Mirrored by resources/js/types/claudeAccounts.ts.
 *
 * @phpstan-type Cell array{accountId: ?int, routeId: ?int}
 * @phpstan-type Cells array{reviews: Cell, observations: Cell, setup: Cell, threads: Cell}
 * @phpstan-type Costs array{reviews: float, observations: float, setup: float}
 * @phpstan-type Meter array{percent: int, resetsAt: string}
 * @phpstan-type Stop array{reason: 'limit'|'secret', window: 'five_hour'|'seven_day'|null, resetsAt: ?string}
 * @phpstan-type Routing array{accounts: list<RoutedAccount>, defaults: Cells, repositories: list<array{slug: string, cells: Cells, costs: Costs}>, sharedAccountId: ?int, fallbackAccountId: ?int, canRouteTeamWork: bool}
 * @phpstan-type RoutedAccount array{
 *     id: int, name: string, icon: string, color: string, isShared: bool, isMine: bool, canManage: bool, usable: bool,
 *     fiveHour: ?Meter, weekly: ?Meter, stop: ?Stop, standIn: ?array{accountId: int, until: string}, stoppedReviews: list<array{repo: string, number: int}>,
 *     waitingThreads: int,
 * }
 */
final class ClaudeAccountRoutesData
{
    private const int COST_DAYS = 7;

    /**
     * @return Routing
     */
    public static function for(User $user, ?Repository $only = null): array
    {
        $slugs = $only !== null ? [(string) $only->slug] : array_values(Repository::query()->selectable()->where('is_active', true)->orderBy('slug')->get(['id', 'slug'])->map(fn (Repository $repository): string => (string) $repository->slug)->all());
        $cells = self::cells($slugs, $user);
        $costs = self::costs($user);

        $repositories = array_map(fn (string $slug): array => ['slug' => $slug, 'cells' => $cells[$slug], 'costs' => [
            'reviews' => $costs[$slug]['reviews'] ?? 0.0, 'observations' => $costs[$slug]['observations'] ?? 0.0, 'setup' => $costs[$slug]['setup'] ?? 0.0,
        ]], $slugs);
        usort($repositories, fn (array $a, array $b): int => [array_sum($b['costs']), $a['slug']] <=> [array_sum($a['costs']), $b['slug']]);

        return [
            'accounts' => self::accounts($user),
            'defaults' => $cells[ClaudeAccountRoute::ALL_REPOSITORIES],
            'repositories' => $repositories,
            'sharedAccountId' => ClaudeAccount::globalSystemAccount()?->id,
            'fallbackAccountId' => app(FallbackAccounts::class)->current()?->id,
            'canRouteTeamWork' => $user->can('routeTeamWork', ClaudeAccount::class),
        ];
    }

    /**
     * The cells of these repositories, and of all repositories under `*`. `accountId` is the account that runs the work,
     * `routeId` the one chosen in that very row.
     *
     * @param  list<string>  $slugs
     * @return array<string, Cells>
     */
    private static function cells(array $slugs, User $user): array
    {
        $resolver = app(ClaudeAccountResolver::class)->preloaded(collect([$user->id]), collect($slugs));
        $routes = ClaudeAccountRoute::query()->get()->mapWithKeys(fn (ClaudeAccountRoute $route): array => ["{$route->repo} {$route->work->value}" => $route->claude_account_id]);
        $mine = UserRepositorySetting::query()->where('user_id', $user->id)->pluck('claude_account_id', 'repo');
        $myDefault = ClaudeAccount::query()->where('owner_user_id', $user->id)->where('is_default', true)->value('id');
        $cells = [];

        foreach ([ClaudeAccountRoute::ALL_REPOSITORIES, ...$slugs] as $slug) {
            $cell = fn (ClaudeAccountWork $work): array => [
                'accountId' => $resolver->routedAccountFor($slug, $work)?->id,
                'routeId' => $routes->get("{$slug} {$work->value}"),
            ];
            $chosen = $slug === ClaudeAccountRoute::ALL_REPOSITORIES ? $myDefault : $mine->get($slug);

            $cells[$slug] = [
                'reviews' => $cell(ClaudeAccountWork::Reviews),
                'observations' => $cell(ClaudeAccountWork::Observations),
                'setup' => $cell(ClaudeAccountWork::Setup),
                'threads' => [
                    'accountId' => $resolver->forNewThread($user, $slug, null, null)->account?->id,
                    'routeId' => $chosen === null ? null : (int) $chosen,
                ],
            ];
        }

        return $cells;
    }

    /**
     * @return list<RoutedAccount>
     */
    private static function accounts(User $user): array
    {
        $accounts = ClaudeAccount::query()
            ->with(['owner', 'coveredBy'])
            ->where(fn ($query) => $query
                ->whereNull('owner_user_id')
                ->orWhere('owner_user_id', $user->id)
                ->orWhere('is_fallback', true)
                ->orWhereIn('id', ClaudeAccountRoute::query()->select('claude_account_id'))
                // A teammate's account can stand in for a shared one.
                ->orWhereIn('id', ClaudeAccount::query()->whereNull('owner_user_id')->where('covered_until', '>', now())->select('covered_by_account_id')))
            ->whereNotNull('validated_at')
            ->orderByRaw('owner_user_id is null')
            ->orderBy('name')
            ->get();
        $samples = self::samples($accounts, $user);
        $waiting = Thread::query()->toBase()
            ->where('blocked_reason', ThreadBlockReason::UsageLimit->value)
            ->whereIn('claude_account_id', $accounts->modelKeys())
            ->groupBy('claude_account_id')
            ->selectRaw('claude_account_id, count(*) as total')
            ->pluck('total', 'claude_account_id');
        $now = CarbonImmutable::now();

        $rows = [];

        foreach ($accounts as $account) {
            $isVisible = $account->isVisibleTo($user);
            $canManage = $user->can('manage', $account);
            $usage = app(UsageHistory::class)->for($samples->get($account->id, collect()), $now);
            $standIn = $account->standIn();
            $showsState = $isVisible || $account->is_fallback;
            $stop = $showsState ? self::stop($account, $usage['current']['sevenDay']['resetsAt'] ?? null, $now) : null;

            $rows[] = [
                'id' => $account->id,
                'name' => $account->nameFor($user),
                'icon' => $account->icon->value,
                'color' => $account->color->value,
                'isShared' => $account->isSystem(),
                'isMine' => $account->owner_user_id === $user->id,
                'canManage' => $canManage,
                'usable' => ! $showsState || $account->isUsable(),
                'fiveHour' => self::meter($usage['current']['fiveHour']),
                'weekly' => self::meter($usage['current']['sevenDay']),
                'stop' => $stop,
                'standIn' => $isVisible && ! $standIn->is($account) ? ['accountId' => $standIn->id, 'until' => (string) $account->covered_until?->toIso8601String()] : null,
                'stoppedReviews' => $canManage ? app(StoppedReviews::class)->on($account) : [],
                'waitingThreads' => $canManage ? (int) $waiting->get($account->id, 0) : 0,
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, ClaudeAccount>  $accounts
     * @return \Illuminate\Support\Collection<int|string, Collection<int, ClaudeAccountUsageSample>>
     */
    private static function samples(Collection $accounts, User $user): \Illuminate\Support\Collection
    {
        $metered = $accounts->filter(fn (ClaudeAccount $account): bool => $account->isVisibleTo($user) && $account->kind !== ClaudeAccountKind::ApiKey);

        return ClaudeAccountUsageSample::query()
            ->whereIn('claude_account_id', $metered->modelKeys())
            ->where('recorded_at', '>=', now()->subDays(8))
            ->orderBy('recorded_at')
            ->get()
            ->groupBy('claude_account_id');
    }

    /**
     * @return ?Stop
     */
    private static function stop(ClaudeAccount $account, ?string $weeklyResetsAt, CarbonImmutable $now): ?array
    {
        if (! $account->isUsable()) {
            return ['reason' => 'secret', 'window' => null, 'resetsAt' => null];
        }

        $resetsAt = app(CoverSharedAccount::class)->limitResetsAt($account, $now);

        if ($resetsAt === null) {
            return null;
        }

        $isWeekly = $resetsAt->gt($now->addHours(5))
            || ($weeklyResetsAt !== null && abs($resetsAt->diffInSeconds(CarbonImmutable::parse($weeklyResetsAt))) < 60);

        return [
            'reason' => 'limit',
            'window' => $isWeekly ? 'seven_day' : 'five_hour',
            'resetsAt' => $resetsAt->toIso8601String(),
        ];
    }

    /**
     * @param  array{percent: int, resetsAt: string, status: string, recordedAt: string, isReset: bool}|null  $meter
     * @return ?Meter
     */
    private static function meter(?array $meter): ?array
    {
        return $meter === null ? null : ['percent' => $meter['percent'], 'resetsAt' => $meter['resetsAt']];
    }

    /**
     * What the team work of each repository cost in the last days, at API rates. What ran on another person's own account
     * is left out: its spending is part of its usage, which only its owner sees.
     *
     * @return array<string, array<string, float>>
     */
    private static function costs(User $user): array
    {
        $sources = implode(',', array_map(fn (string $source): string => "'{$source}'", RunawayGuard::SELF_STARTED_SOURCES));
        $work = "case when kind in ('review', 'review_deep') then 'reviews' when kind = 'setup' then 'setup' when source in ({$sources}) then 'observations' end";
        $costs = [];

        TaskRun::query()->toBase()
            ->where('started_at', '>=', now()->subDays(self::COST_DAYS))
            ->whereNotNull('repo')
            ->where(fn ($query) => $query->whereNull('claude_account_id')->orWhereNotIn('claude_account_id', ClaudeAccount::query()
                ->whereNotNull('owner_user_id')->where('owner_user_id', '!=', $user->id)->select('id')))
            ->groupBy('repo')
            ->groupByRaw($work)
            ->selectRaw("repo, {$work} as work, sum(" . UsageBreakdown::COST . ') as cost')
            ->get()
            ->each(function (object $row) use (&$costs): void {
                if ($row->work !== null) {
                    $costs[(string) $row->repo][(string) $row->work] = round((float) $row->cost, 2);
                }
            });

        return $costs;
    }
}
