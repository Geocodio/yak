<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the runs of an automation cost, from the turns that belong to them. Owner: capacity.
 */
class AutomationCost
{
    /**
     * @return float|null dollars; null while nothing is known
     */
    public function forRun(AutomationRun $run): ?float
    {
        return $this->forRuns([$run->id])[$run->id];
    }

    /**
     * One grouped query for all the runs; a run with no turns is null.
     *
     * @param  list<int>  $runIds
     * @return array<int, float|null>
     */
    public function forRuns(array $runIds): array
    {
        $costs = [];
        $total = 'sum(coalesce(task_runs.cost_usd, 0) + coalesce(task_runs.recorded_cost_usd, 0))';
        // Two queries, so each finds its turns by its own index: the turns marked with the run, and the unmarked turns of the threads the run started.
        $marked = TaskRun::query()->selectRaw("automation_run_id as cost_run_id, {$total} as total")
            ->whereIn('automation_run_id', $runIds)->groupBy('automation_run_id')->pluck('total', 'cost_run_id');
        $unmarked = TaskRun::query()->selectRaw("started.automation_run_id as cost_run_id, {$total} as total")
            ->join('threads as started', 'started.id', '=', 'task_runs.thread_id')
            ->whereIn('started.automation_run_id', $runIds)->whereNull('task_runs.automation_run_id')
            ->groupBy('started.automation_run_id')->pluck('total', 'cost_run_id');

        foreach ($runIds as $runId) {
            $costs[$runId] = $marked->has($runId) || $unmarked->has($runId) ? round((float) ($marked[$runId] ?? 0) + (float) ($unmarked[$runId] ?? 0), 4) : null;
        }

        return $costs;
    }

    /**
     * @param  CarbonImmutable  $month  any moment of the month
     * @return float|null dollars; null while nothing is known
     */
    public function forMonth(Automation $automation, CarbonImmutable $month): ?float
    {
        return $this->sum($automation->runs()->select('id')->getQuery(), $month);
    }

    /**
     * Cost is for the person it acts for and for admins only.
     */
    public function visibleTo(User $user, Automation $automation): bool
    {
        return $user->isAdmin() || $automation->created_by_user_id === $user->id;
    }

    /**
     * The cost of the turns that belong to the runs: the ones marked with the run, and the turns of threads that the
     * run started or runs in (sub-threads and threads it started) that no other run claimed. Two aggregate queries, so
     * each finds its turns by its own index and counts and sums them in one pass.
     *
     * @param  Builder<AutomationRun>  $runIds  a query that selects the ids of the runs
     */
    private function sum(Builder $runIds, ?CarbonImmutable $month): ?float
    {
        $total = 'count(*) as turns, sum(coalesce(task_runs.cost_usd, 0) + coalesce(task_runs.recorded_cost_usd, 0)) as total';
        $inMonth = fn (Builder $query): Builder => $query->when($month !== null, fn (Builder $query) => $query->whereBetween('task_runs.created_at', [$month?->startOfMonth(), $month?->endOfMonth()]));

        $marked = $inMonth(TaskRun::query()->selectRaw($total)->whereIn('task_runs.automation_run_id', $runIds))->toBase()->first();
        $unmarked = $inMonth(TaskRun::query()->selectRaw($total)->join('threads as started', 'started.id', '=', 'task_runs.thread_id')
            ->whereIn('started.automation_run_id', $runIds)->whereNull('task_runs.automation_run_id'))->toBase()->first();

        if ((int) ($marked->turns ?? 0) + (int) ($unmarked->turns ?? 0) === 0) {
            return null;
        }

        return round((float) ($marked->total ?? 0) + (float) ($unmarked->total ?? 0), 4);
    }
}
