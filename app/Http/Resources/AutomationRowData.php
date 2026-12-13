<?php

namespace App\Http\Resources;

use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionAccess;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One automation as the Automations page shows it. The array shape is the source of truth for `AutomationRow` in `resources/js/types/automations.ts`.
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
        $loaded ??= self::load(collect([$automation]), $viewer);
        $check = $automation->check;
        $isHidden = ! self::mayReadDetails($automation, $viewer);
        $runs = $isHidden ? [] : ($loaded['runs'][$automation->id] ?? []);
        $lastResult = $isHidden ? null : $loaded['lastResults']->get($automation->id);

        return [
            'id' => $automation->public_id,
            'name' => $automation->name,
            'prompt' => $isHidden ? '' : $automation->prompt,
            'trigger' => $automation->trigger->value,
            'schedule' => $isHidden ? null : $automation->schedule,
            'timezone' => $isHidden ? null : $automation->timezone,
            'check' => $check === null || $isHidden ? null : [...$check, 'connectionName' => $loaded['connections']->get($check['connectionId'] ?? 0)],
            'repository' => $isHidden ? null : $automation->repository,
            'claudeAccountId' => $automation->claude_account_id,
            'runsOn' => $isHidden ? ['isPrivate' => true, 'account' => null, 'model' => null, 'effort' => null] : self::runsOn($automation, $viewer, $loaded['accounts']),
            'model' => $automation->model,
            'effort' => $automation->effort,
            'tell' => $isHidden ? [] : $loaded['users']->only($automation->tell_user_ids)->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->values()->all(),
            'allowedWrites' => $isHidden ? [] : $automation->allowed_writes,
            'dailyLimit' => $automation->daily_limit,
            'isActive' => $automation->is_active,
            'isDraft' => $automation->is_draft,
            'pausedReason' => $automation->paused_reason,
            'nextRunAt' => $automation->next_run_at?->toIso8601String(),
            'triggerText' => $isHidden ? '' : self::triggerText($automation, $loaded['connections']),
            'hasCallAddress' => $automation->call_token_hash !== null,
            'createdBy' => $automation->createdBy?->name,
            'lastResult' => $lastResult === null ? null : self::mark($lastResult, $viewer),
            'runs' => array_map(fn (AutomationRun $run): array => self::mark($run, $viewer), $runs),
            'readings' => self::readings($automation, $runs, $loaded['readableConnectionIds']),
            'canEdit' => ! $isHidden && self::canEdit($automation, $viewer),
        ];
    }

    /**
     * What an automation on a personal account shows to people other than the person who turned it on: its name and its switch.
     */
    public static function mayReadDetails(Automation $automation, User $viewer): bool
    {
        if ($automation->created_by_user_id === $viewer->id || $automation->claude_account_id === null) {
            return true;
        }

        return ! ClaudeAccount::query()->whereKey($automation->claude_account_id)->whereNotNull('owner_user_id')->exists();
    }

    public static function canEdit(Automation $automation, User $viewer): bool
    {
        return $viewer->isAdmin() || $automation->created_by_user_id === $viewer->id;
    }

    /**
     * The account and model the next run uses, resolved for the person it acts for. A personal account is named only to its owner.
     *
     * @return array{isPrivate: bool, account: array{id: int, name: string, icon: string, color: string}|null, model: string|null, effort: string|null}
     */
    private static function runsOn(Automation $automation, User $viewer, ClaudeAccountResolver $accounts): array
    {
        $resolved = $accounts->forNewThread($automation->createdBy ?? $viewer, $automation->repository ?? Repository::WORKSPACE_SLUG, $automation->claude_account_id, $automation->model, $automation->effort);
        $account = $resolved->account;
        $isPrivate = $account !== null && ! $account->isSystem();

        return [
            'isPrivate' => $isPrivate,
            'account' => $account === null || ($isPrivate && $account->owner_user_id !== $viewer->id) ? null : ['id' => $account->id, 'name' => $account->name, 'icon' => $account->icon->value, 'color' => $account->color->value],
            'model' => $resolved->model,
            'effort' => $resolved->effort,
        ];
    }

    /**
     * The numbers a check read, oldest first. They come from a connection, so only a person who may use that connection gets them.
     *
     * @param  array<int, AutomationRun>  $runs
     * @param  list<int>  $readableConnectionIds
     * @return list<array{at: string, value: float, isFound: bool}>
     */
    private static function readings(Automation $automation, array $runs, array $readableConnectionIds): array
    {
        if (! in_array((int) ($automation->check['connectionId'] ?? 0), $readableConnectionIds, true)) {
            return [];
        }

        return array_values(collect($runs)->filter(fn (AutomationRun $run): bool => $run->reading !== null)->reverse()->map(fn (AutomationRun $run): array => [
            'at' => ($run->started_at ?? $run->created_at)?->toIso8601String() ?? '',
            'value' => (float) $run->reading,
            'isFound' => $run->state === AutomationRunState::Result,
        ])->all());
    }

    /**
     * The headline and the thread link only go to a viewer who may open the thread; others see the time and the state.
     *
     * @return RunMark
     */
    public static function mark(AutomationRun $run, User $viewer): array
    {
        $mayOpen = $run->thread !== null && app(ThreadAccess::class)->canSee($viewer, $run->thread);

        return [
            'id' => $run->id,
            'state' => $run->state->value,
            'headline' => $mayOpen ? $run->headline : null,
            'at' => ($run->finished_at ?? $run->started_at ?? $run->created_at)?->toIso8601String() ?? '',
            'threadId' => $mayOpen ? $run->thread->public_id : null,
        ];
    }

    /**
     * @param  Collection<int, string>|null  $connectionNames  connection names by id, when the page already read them
     */
    public static function triggerText(Automation $automation, ?Collection $connectionNames = null): string
    {
        return match ($automation->trigger) {
            AutomationTrigger::Call => 'When another tool calls',
            AutomationTrigger::Check => self::checkText($automation, $connectionNames),
            AutomationTrigger::Time => self::timeText($automation),
        };
    }

    private static function timeText(Automation $automation): string
    {
        $schedule = $automation->schedule ?? [];
        $at = $schedule['at'] ?? '09:00';
        $zone = $automation->timezone ?: 'UTC';
        $days = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

        return match ($schedule['every'] ?? 'day') {
            'hour' => substr($at, 3) === '00' ? 'Every hour' : 'Every hour, ' . (int) substr($at, 3) . ' minutes past',
            'weekday' => "Every weekday at {$at} ({$zone})",
            'week' => 'Every ' . $days[(int) ($schedule['dayOfWeek'] ?? 1)] . " at {$at} ({$zone})",
            'month' => 'Every month on day ' . (int) ($schedule['dayOfMonth'] ?? 1) . " at {$at} ({$zone})",
            default => "Every day at {$at} ({$zone})",
        };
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

        return [
            'runs' => self::ranked($ids, null)->where('rank_in_automation', '<=', self::RUNS_SHOWN)->orderByDesc('id')->get()->groupBy('automation_id')->map(fn (Collection $group): array => $group->values()->all())->all(),
            'lastResults' => self::ranked($ids, AutomationRunState::Result)->where('rank_in_automation', 1)->get()->keyBy('automation_id'),
            'users' => User::query()->whereIn('id', $automations->flatMap(fn (Automation $automation): array => $automation->tell_user_ids)->unique()->all())->get(['id', 'name'])->keyBy('id'),
            'connections' => $connections->pluck('name', 'id'),
            'readableConnectionIds' => array_values($connections->filter(fn (Connection $connection): bool => app(ConnectionAccess::class)->mayUse($viewer, $connection))->pluck('id')->all()),
            'accounts' => app(ClaudeAccountResolver::class)->preloaded($starterIds, $repositories),
        ];
    }

    /**
     * The runs of the automations, numbered newest first inside each automation, with their thread.
     *
     * @param  list<int>  $ids
     * @return Builder<AutomationRun>
     */
    private static function ranked(array $ids, ?AutomationRunState $state): Builder
    {
        return AutomationRun::query()
            ->fromSub(
                AutomationRun::query()->whereIn('automation_id', $ids)->when($state, fn (Builder $query) => $query->where('state', $state))
                    ->selectRaw('automation_runs.*, row_number() over (partition by automation_id order by id desc) as rank_in_automation'),
                'automation_runs',
            )
            ->with('thread');
    }
}
