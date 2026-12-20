<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
        $turns = TaskRun::query()
            ->selectRaw('coalesce(task_runs.automation_run_id, started.automation_run_id) as cost_run_id, sum(coalesce(task_runs.cost_usd, 0) + coalesce(task_runs.recorded_cost_usd, 0)) as total')
            ->leftJoin('threads as started', fn ($join) => $join->on('started.id', '=', 'task_runs.thread_id')->whereNull('task_runs.automation_run_id'))
            ->where(fn (Builder $query) => $query->whereIn('task_runs.automation_run_id', $runIds)->orWhereIn('started.automation_run_id', $runIds))
            ->groupBy('cost_run_id')
            ->pluck('total', 'cost_run_id');

        foreach ($runIds as $runId) {
            $costs[$runId] = $turns->has($runId) ? round((float) $turns[$runId], 4) : null;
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
     * run started or runs in (sub-threads and threads it started) that no other run claimed.
     *
     * @param  Builder<AutomationRun>|list<int>  $runIds
     */
    private function sum(Builder|array $runIds, ?CarbonImmutable $month): ?float
    {
        $turns = TaskRun::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('automation_run_id', $runIds)
                ->orWhere(fn (Builder $unmarked) => $unmarked->whereNull('automation_run_id')->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->whereIn('automation_run_id', $runIds)->select('id'))))
            ->when($month !== null, fn (Builder $query) => $query->whereBetween('created_at', [$month?->startOfMonth(), $month?->endOfMonth()]));

        return $turns->exists() ? round((float) $turns->sum(DB::raw('coalesce(cost_usd, 0) + coalesce(recorded_cost_usd, 0)')), 4) : null;
    }
}
