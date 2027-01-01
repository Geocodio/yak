<?php

namespace App\Services\ClaudeAccounts;

use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Support\TaskPageUrl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Where the usage of a Claude account goes: its runs in five groups of work,
 * priced at API rates, and for one group the parts, models and the threads or
 * pull requests that used the most. A question to Ask Yak is private: the group has its
 * total for the whole account, and lists only the viewer's own days.
 *
 * @phpstan-type Totals array{runs: int, costUsd: float}
 * @phpstan-type Period array{accountId: int, days: int, groups: array{deep: Totals, fast: Totals, thread: Totals, setup: Totals, ask: Totals}}
 * @phpstan-type Share array{name: string, costUsd: float}
 * @phpstan-type Item array{title: string, detail: string, url: ?string, costUsd: float, lastAt: string}
 * @phpstan-type Detail array{accountId: int, group: string, days: int, byPart: ?list<Share>, byModel: list<Share>, items: list<Item>, itemCount: int}
 */
final class UsageBreakdown
{
    public const PERIODS = [7, 14, 35];

    public const GROUPS = ['deep', 'fast', 'thread', 'setup', 'ask'];

    public const MAX_ITEMS = 200;

    /** What a run of the account costs: review runs record `cost_usd`, thread turns `recorded_cost_usd`. */
    public const COST = 'cost_usd + recorded_cost_usd';

    private const GROUP_CASE = "case when kind = 'review_deep' then 'deep' when kind = 'review' then 'fast' when kind = 'setup' then 'setup' when kind = 'ask' then 'ask' else 'thread' end";

    /**
     * Token weights relative to plain input, the same ratios on every Claude
     * model, used to split a model's cost between the parts of a run.
     */
    private const TOKEN_WEIGHTS = ['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_creation' => 1.25];

    /**
     * @param  array<int, int>  $accountIds
     * @return list<Period>
     */
    public function periods(array $accountIds, CarbonImmutable $now): array
    {
        $select = ['claude_account_id', DB::raw(self::GROUP_CASE . ' as work')];
        $bindings = [];

        foreach (self::PERIODS as $days) {
            $select[] = DB::raw("sum(case when started_at >= ? then 1 else 0 end) as runs_{$days}");
            $select[] = DB::raw('sum(case when started_at >= ? then ' . self::COST . " else 0 end) as cost_{$days}");
            $bindings[] = $now->subDays($days);
            $bindings[] = $now->subDays($days);
        }

        $rows = TaskRun::query()
            ->select($select)
            ->addBinding($bindings, 'select')
            ->whereIn('claude_account_id', $accountIds)
            ->where('started_at', '>=', $now->subDays(max(self::PERIODS)))
            ->groupBy('claude_account_id', DB::raw(self::GROUP_CASE))
            ->toBase()
            ->get();

        $periods = [];

        foreach ($accountIds as $accountId) {
            foreach (self::PERIODS as $days) {
                $groups = array_fill_keys(self::GROUPS, ['runs' => 0, 'costUsd' => 0.0]);

                foreach ($rows->where('claude_account_id', $accountId) as $row) {
                    $groups[$row->work] = ['runs' => (int) $row->{"runs_{$days}"}, 'costUsd' => round((float) $row->{"cost_{$days}"}, 2)];
                }

                /** @var array{deep: Totals, fast: Totals, thread: Totals, setup: Totals, ask: Totals} $groups */
                $periods[] = ['accountId' => $accountId, 'days' => $days, 'groups' => $groups];
            }
        }

        return $periods;
    }

    /**
     * @return Detail
     */
    public function detail(int $accountId, string $group, int $days, int $limit, CarbonImmutable $now, User $viewer): array
    {
        $runs = fn (): Builder => TaskRun::query()
            ->where('claude_account_id', $accountId)
            ->where('started_at', '>=', $now->subDays($days))
            ->whereRaw(self::GROUP_CASE . ' = ?', [$group]);

        $usage = $runs()->get(['id', 'cost_usd', 'recorded_cost_usd', 'model_usage', 'part_usage']);

        if ($group === 'ask') {
            $ownDays = $this->ownDays($runs(), $viewer);

            return ['accountId' => $accountId, 'group' => $group, 'days' => $days, 'byPart' => null, 'byModel' => $this->byModel($usage), 'items' => array_slice($ownDays, 0, $limit), 'itemCount' => count($ownDays)];
        }

        $isThread = $group === 'thread';

        $itemKeys = $isThread
            ? [DB::raw('coalesce(thread_id, 0) as thread_key'), DB::raw('case when thread_id is null then yak_task_id else 0 end as task_key')]
            : [DB::raw('0 as thread_key'), DB::raw('yak_task_id as task_key')];
        $grouped = $runs()
            ->toBase()
            ->select($itemKeys)
            ->selectRaw('sum(' . self::COST . ') as cost, count(*) as runs, max(started_at) as last_at')
            ->groupBy($isThread ? [DB::raw('coalesce(thread_id, 0)'), DB::raw('case when thread_id is null then yak_task_id else 0 end')] : ['yak_task_id']);

        $itemCount = DB::query()->fromSub(clone $grouped, 'items')->count();
        /** @var list<object{thread_key: int|string, task_key: int|string, runs: int|string, cost: float|string, last_at: string}> $top */
        $top = $grouped->orderByDesc('cost')->limit(min(max($limit, 1), self::MAX_ITEMS))->get()->all();

        return [
            'accountId' => $accountId,
            'group' => $group,
            'days' => $days,
            'byPart' => $group === 'deep' ? $this->byPart($usage) : null,
            'byModel' => $this->byModel($usage),
            'items' => $this->items($top),
            'itemCount' => $itemCount,
        ];
    }

    /**
     * The viewer's own questions, a row per day, most usage first. Nobody else's are named or counted per person.
     *
     * @param  Builder<TaskRun>  $runs
     * @return list<Item>
     */
    private function ownDays(Builder $runs, User $viewer): array
    {
        /** @var list<object{day: string, runs: int|string, cost: float|string, last_at: string}> $rows */
        $rows = $runs->where('driver_user_id', $viewer->id)->toBase()
            ->selectRaw('date(started_at) as day, count(*) as runs, sum(' . self::COST . ') as cost, max(started_at) as last_at')
            ->groupByRaw('date(started_at)')->orderByDesc('cost')->get()->all();

        return array_map(fn (object $row): array => [
            'title' => 'Your questions of ' . CarbonImmutable::parse($row->day)->format('F j'),
            'detail' => (int) $row->runs === 1 ? '1 question' : "{$row->runs} questions",
            'url' => null,
            'costUsd' => round((float) $row->cost, 2),
            'lastAt' => CarbonImmutable::parse($row->last_at)->toIso8601String(),
        ], $rows);
    }

    /**
     * @param  iterable<TaskRun>  $runs
     * @return list<Share>
     */
    private function byModel(iterable $runs): array
    {
        $costs = [];
        $total = 0.0;

        foreach ($runs as $run) {
            $total += (float) $run->cost_usd + (float) $run->recorded_cost_usd;

            foreach ($run->model_usage ?? [] as $model => $usage) {
                $costs[$this->modelLabel((string) $model)] = ($costs[$this->modelLabel((string) $model)] ?? 0.0) + (float) ($usage['cost_usd'] ?? 0);
            }
        }

        return $this->shares($costs, $total);
    }

    /**
     * Splits each model's cost of a run between the parts that used that
     * model, by weighted tokens. The rest of a run, and runs from before
     * parts were recorded, stay in `Not split`.
     *
     * @param  iterable<TaskRun>  $runs
     * @return list<Share>
     */
    private function byPart(iterable $runs): array
    {
        $costs = [];
        $total = 0.0;

        foreach ($runs as $run) {
            $total += (float) $run->cost_usd + (float) $run->recorded_cost_usd;

            foreach ($run->part_usage ?? [] as $part => $models) {
                foreach ($models as $model => $tokens) {
                    $modelUsage = $run->model_usage[$model] ?? null;
                    $modelWeight = is_array($modelUsage) ? $this->weight($modelUsage) : 0.0;

                    if ($modelWeight > 0) {
                        $label = $this->partLabel((string) $part);
                        $costs[$label] = ($costs[$label] ?? 0.0) + (float) ($modelUsage['cost_usd'] ?? 0) * min(1.0, $this->weight($tokens) / $modelWeight);
                    }
                }
            }
        }

        return $this->shares($costs, $total, 'Not split');
    }

    /**
     * @param  array<string, float>  $costs
     * @return list<Share>
     */
    private function shares(array $costs, float $total, string $rest = 'Other'): array
    {
        arsort($costs);
        $shares = [];

        foreach ($costs as $name => $cost) {
            if ($cost >= 0.005) {
                $shares[] = ['name' => (string) $name, 'costUsd' => round($cost, 2)];
            }
        }

        $remaining = $total - array_sum($costs);

        if ($remaining >= 0.005) {
            $shares[] = ['name' => $rest, 'costUsd' => round($remaining, 2)];
        }

        return $shares;
    }

    /**
     * @param  array<string, int|float|null>  $tokens
     */
    private function weight(array $tokens): float
    {
        $weight = 0.0;

        foreach (self::TOKEN_WEIGHTS as $key => $factor) {
            $weight += (float) ($tokens[$key] ?? 0) * $factor;
        }

        return $weight;
    }

    private function partLabel(string $part): string
    {
        return match ($part) {
            'planning' => 'Lead: planning',
            'merge' => 'Lead: merging',
            'proving' => 'Proving findings',
            default => ucfirst(str_replace(['-', '_'], ' ', $part)),
        };
    }

    private function modelLabel(string $model): string
    {
        static $labels = null;

        try {
            $labels ??= app(ClaudeModelCatalog::class)->labels();
        } catch (Throwable) {
            $labels = [];
        }

        return $labels[$model] ?? $model;
    }

    /**
     * @param  list<object{thread_key: int|string, task_key: int|string, runs: int|string, cost: float|string, last_at: string}>  $rows
     * @return list<Item>
     */
    private function items(array $rows): array
    {
        $threads = Thread::query()->whereIn('id', array_map(fn (object $row): int => (int) $row->thread_key, $rows))->get()->keyBy('id');
        $tasks = YakTask::query()->whereIn('id', array_map(fn (object $row): int => (int) $row->task_key, $rows))->get()->keyBy('id');
        $items = [];

        foreach ($rows as $row) {
            $thread = $threads->get((int) $row->thread_key);
            $task = $tasks->get((int) $row->task_key);
            $runs = (int) $row->runs;

            if ($thread !== null) {
                $item = ['title' => $thread->title, 'detail' => $thread->repo . ' · ' . $runs . ($runs === 1 ? ' turn' : ' turns'), 'url' => route('threads.show', $thread, false)];
            } elseif ($task !== null) {
                $number = $task->pullRequestNumber();
                $item = [
                    'title' => (string) ($task->title ?? $task->repo),
                    'detail' => $number !== null ? "{$task->repo} #{$number}" : (string) $task->repo,
                    'url' => TaskPageUrl::for($task, absolute: false),
                ];
            } else {
                $item = ['title' => 'Deleted', 'detail' => '', 'url' => null];
            }

            $items[] = $item + ['costUsd' => round((float) $row->cost, 2), 'lastAt' => CarbonImmutable::parse($row->last_at)->toIso8601String()];
        }

        return $items;
    }
}
