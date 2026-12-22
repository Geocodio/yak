<?php

namespace App\Http\Resources;

use App\Enums\AutomationEventKind;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionAccess;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One automation as the Automations page shows it. The array shape is the source of truth for `AutomationRow` in `resources/js/types/automations.ts`.
 * A viewer who may not read its details gets a `NameOnlyAutomation` with nothing but its name, its person and its switch.
 *
 * @phpstan-type RunMark array{id: int, state: string, headline: string|null, at: string, threadId: string|null}
 * @phpstan-type AutomationRowShape array<string, mixed>
 */
final class AutomationRowData
{
    public const RUNS_SHOWN = 24;

    /**
     * @param  array{runs: array<int, array<int, AutomationRun>>, lastResults: Collection<int, AutomationRun>, users: Collection<int, User>, connections: Collection<int, string>, readableConnectionIds: list<int>, accounts: ClaudeAccountResolver}|null  $loaded  what `many` read for the whole page
     * @return AutomationRowShape
     */
    public static function for(Automation $automation, User $viewer, ?array $loaded = null): array
    {
        if (! app(AutomationAccess::class)->mayReadDetails($automation, $viewer)) {
            return ['id' => $automation->public_id, 'name' => $automation->name, 'isActive' => $automation->is_active, 'createdBy' => $automation->createdBy?->name, 'isNameOnly' => true];
        }

        $loaded ??= self::load(collect([$automation]), $viewer);
        $check = $automation->check;
        $runs = $loaded['runs'][$automation->id] ?? [];
        $lastResult = $loaded['lastResults']->get($automation->id);

        return [
            'id' => $automation->public_id,
            'revision' => $automation->revision(),
            'name' => $automation->name,
            'prompt' => $automation->prompt,
            'trigger' => $automation->trigger->value,
            'schedule' => $automation->schedule,
            'timezone' => $automation->timezone,
            'check' => $check === null ? null : [...$check, 'connectionName' => $loaded['connections']->get($check['connectionId'] ?? 0)],
            'repository' => $automation->repository !== null && app(AutomationAccess::class)->mayOpenRepository($viewer, $automation->repository) ? $automation->repository : null,
            'repositories' => app(AutomationAccess::class)->openAmong($automation->repositories ?? ($automation->repository === null ? [] : [$automation->repository]), $viewer),
            'repositoryMode' => $automation->repository_mode->value,
            'builtIn' => $automation->built_in,
            'claudeAccountId' => $automation->claude_account_id,
            'runsOn' => self::runsOn($automation, $viewer, $loaded['accounts']),
            'model' => $automation->model,
            'effort' => $automation->effort,
            'tell' => $loaded['users']->only($automation->tell_user_ids ?? [])->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->values()->all(),
            'allowedWrites' => $automation->allowed_writes,
            'dailyLimit' => $automation->daily_limit,
            'isActive' => $automation->is_active,
            'isDraft' => $automation->is_draft,
            'isPrivate' => $automation->is_private,
            'isMine' => $automation->created_by_user_id === $viewer->id,
            'canMakePrivate' => app(AutomationAccess::class)->mayMakePrivate($automation, $viewer),
            'pausedReason' => $automation->paused_reason,
            'nextRunAt' => $automation->next_run_at?->toIso8601String(),
            'triggerText' => self::triggerText($automation, $loaded['connections']),
            'hasCallAddress' => $automation->call_token_hash !== null,
            'createdBy' => $automation->createdBy?->name,
            'lastResult' => $lastResult === null ? null : self::mark($lastResult, $viewer),
            'runs' => array_map(fn (AutomationRun $run): array => self::mark($run, $viewer), $runs),
            'readings' => self::readings($automation, $runs, $loaded['readableConnectionIds']),
            'canEdit' => app(AutomationAccess::class)->canChange($automation, $viewer),
        ];
    }

    /**
     * The account and model the next run uses, resolved for the person it acts for. A personal account is named only to its owner.
     *
     * @return array{account: array{id: int, name: string, icon: string, color: string, isSystem: bool}|null, model: string|null, effort: string|null}
     */
    private static function runsOn(Automation $automation, User $viewer, ClaudeAccountResolver $accounts): array
    {
        $resolved = $automation->resolveAccount($accounts, $automation->createdBy ?? $viewer);
        $account = $resolved->account;

        return [
            'account' => $account === null || (! $account->isSystem() && $account->owner_user_id !== $viewer->id) ? null : ['id' => $account->id, 'name' => $account->name, 'icon' => $account->icon->value, 'color' => $account->color->value, 'isSystem' => $account->isSystem()],
            'model' => $resolved->model,
            'effort' => $resolved->effort,
        ];
    }

    /**
     * The numbers that the check as it is now read, oldest first. A number goes only to a person who may use the connection it came from.
     *
     * @param  array<int, AutomationRun>  $runs
     * @param  list<int>  $readableConnectionIds
     * @return list<array{at: string, value: float, isFound: bool}>
     */
    private static function readings(Automation $automation, array $runs, array $readableConnectionIds): array
    {
        $checkKey = $automation->checkKey();

        return array_values(collect($runs)->filter(fn (AutomationRun $run): bool => $run->reading !== null && $run->check_key === $checkKey && in_array($run->connection_id, $readableConnectionIds, true))->reverse()->map(fn (AutomationRun $run): array => [
            'at' => ($run->started_at ?? $run->created_at)?->toIso8601String() ?? '',
            'value' => (float) $run->reading,
            'isFound' => $run->state === AutomationRunState::Result,
        ])->all());
    }

    /**
     * The headline and the thread link only go to a viewer who may open the thread; others see the time and the state.
     * The reason why a run did not happen or failed is a sentence of Yak itself, so everybody who reads the details gets it.
     *
     * @return RunMark
     */
    public static function mark(AutomationRun $run, User $viewer): array
    {
        $mayOpen = $run->thread !== null && app(ThreadAccess::class)->canSee($viewer, $run->thread);

        return [
            'id' => $run->id,
            'state' => $run->state->value,
            'headline' => $mayOpen || in_array($run->state, [AutomationRunState::Skipped, AutomationRunState::Failed], true) ? $run->headline : null,
            'at' => ($run->finished_at ?? $run->started_at ?? $run->created_at)?->toIso8601String() ?? '',
            'threadId' => $mayOpen ? $run->thread->public_id : null,
        ];
    }

    /**
     * Null for a time: the browser writes it, in the clock and the time zone of the person who looks.
     *
     * @param  Collection<int, string>|null  $connectionNames  connection names by id, when the page already read them
     */
    public static function triggerText(Automation $automation, ?Collection $connectionNames = null): ?string
    {
        return match ($automation->trigger) {
            AutomationTrigger::Call => 'When another tool calls',
            AutomationTrigger::Check => self::checkText($automation, $connectionNames),
            AutomationTrigger::Event => self::eventText($automation),
            // A built-in without a schedule of its own runs on the one Yak keeps for it.
            AutomationTrigger::Time => $automation->schedule === null && $automation->built_in !== null ? BuiltInAutomation::tryFrom($automation->built_in)?->triggerText() : null,
        };
    }

    /**
     * `When a pull request was merged, once a day`: the events it waits for and how they are collected.
     */
    private static function eventText(Automation $automation): string
    {
        $labels = collect($automation->event_trigger['kinds'] ?? [])
            ->map(fn (string $kind): ?string => AutomationEventKind::tryFrom($kind)?->label())
            ->filter()
            ->map(fn (string $label): string => preg_match('/^[A-Z](?![A-Z])/', $label) === 1 ? Str::lcfirst($label) : $label)
            ->values();
        $what = $labels->isEmpty() ? 'something happens' : ($labels->count() > 2 ? "{$labels->first()} or " . ($labels->count() - 1) . ' other events happen' : $labels->join(' or '));
        $when = match ($automation->event_trigger['batch'] ?? 'each') {
            'hour' => ', once an hour',
            'day' => ', once a day',
            default => '',
        };

        return "When {$what}{$when}";
    }

    /**
     * @param  Collection<int, string>|null  $connectionNames
     */
    private static function checkText(Automation $automation, ?Collection $connectionNames): string
    {
        $check = $automation->check ?? [];
        $name = ($connectionNames?->get($check['connectionId'] ?? 0) ?? Connection::query()->whereKey($check['connectionId'] ?? 0)->value('name')) ?? 'a connection';
        $rule = $check['rule'] ?? ['kind' => 'above', 'value' => 0];
        $every = (int) ($check['everyMinutes'] ?? 60);
        $when = match ($rule['kind']) {
            'below' => "is below {$rule['value']}",
            'change' => "moves by more than {$rule['value']}%",
            default => "is above {$rule['value']}",
        };
        $often = match (true) {
            $every === 60 => 'Every hour',
            $every === 1440 => 'Every day',
            $every % 60 === 0 => 'Every ' . ($every / 60) . ' hours',
            default => "Every {$every} minutes",
        };

        return "{$often}, checks if a number from {$name} {$when}";
    }

    /**
     * @param  Collection<int, Automation>  $automations
     * @return list<AutomationRowShape>
     */
    public static function many(Collection $automations, User $viewer): array
    {
        $loaded = self::load($automations, $viewer);

        return array_values($automations->map(fn (Automation $automation): array => self::for($automation, $viewer, $loaded))->all());
    }

    /**
     * Reads the runs, the last results, the people to tell, the connections and the Claude accounts of all automations at once.
     *
     * @param  Collection<int, Automation>  $automations
     * @return array{runs: array<int, array<int, AutomationRun>>, lastResults: Collection<int, AutomationRun>, users: Collection<int, User>, connections: Collection<int, string>, readableConnectionIds: list<int>, accounts: ClaudeAccountResolver}
     */
    private static function load(Collection $automations, User $viewer): array
    {
        $ids = array_values($automations->pluck('id')->all());
        $connections = Connection::query()->whereIn('id', $automations->map(fn (Automation $automation): mixed => $automation->check['connectionId'] ?? null)->filter()->unique()->all())->get();
        $starterIds = $automations->map(fn (Automation $automation): int => $automation->created_by_user_id ?? $viewer->id)->unique()->values();
        $repositories = $automations->map(fn (Automation $automation): string => $automation->repository ?? Repository::WORKSPACE_SLUG)->unique()->values();

        $runs = self::newest($ids, null, self::RUNS_SHOWN, $viewer)->orderByDesc('automation_runs.id')->get();
        $lastResults = self::newest($ids, AutomationRunState::Result, 1, $viewer)->get();
        app(RepositoryPeople::class)->readFamilies([...$runs->pluck('thread'), ...$lastResults->pluck('thread')]);

        return [
            'runs' => $runs->groupBy('automation_id')->map(fn (Collection $group): array => $group->values()->all())->all(),
            'lastResults' => $lastResults->keyBy('automation_id'),
            'users' => User::query()->whereIn('id', $automations->flatMap(fn (Automation $automation): array => $automation->tell_user_ids ?? [])->unique()->all())->get(['id', 'name'])->keyBy('id'),
            'connections' => $connections->pluck('name', 'id'),
            'readableConnectionIds' => array_values($connections->filter(fn (Connection $connection): bool => app(ConnectionAccess::class)->mayUse($viewer, $connection))->pluck('id')->all()),
            'accounts' => app(ClaudeAccountResolver::class)->preloaded($starterIds, $repositories),
        ];
    }

    /**
     * The newest runs of each automation, with their thread. Each automation reads only its own newest ids from the
     * (automation_id, id) index, so a long history of runs costs nothing on a poll of the list.
     *
     * @param  list<int>  $ids
     * @return Builder<AutomationRun>
     */
    private static function newest(array $ids, ?AutomationRunState $state, int $limit, User $viewer): Builder
    {
        $access = app(AutomationAccess::class);
        $newestIds = AutomationRun::query()->select('id as newest_id')->whereRaw('1 = 0');

        foreach ($ids as $id) {
            $newestIds->unionAll($access->onlyOpen(AutomationRun::query()->select('id as newest_id')->where('automation_id', $id)->when($state, fn (Builder $query) => $query->where('state', $state))->orderByDesc('id')->limit($limit), 'repository', $viewer));
        }

        return AutomationRun::query()
            ->joinSub($newestIds, 'newest', 'newest.newest_id', '=', 'automation_runs.id')
            ->select('automation_runs.*')
            ->with('thread');
    }
}
