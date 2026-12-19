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
        return $this->sum([$run->id], null);
    }

    /**
     * @param  CarbonImmutable  $month  any moment of the month
     * @return float|null dollars; null while nothing is known
     */
    public function forMonth(Automation $automation, CarbonImmutable $month): ?float
    {
        return $this->sum($automation->runs()->pluck('id')->map(fn ($id): int => (int) $id)->all(), $month);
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
     * @param  array<int, int>  $runIds
     */
    private function sum(array $runIds, ?CarbonImmutable $month): ?float
    {
        $turns = TaskRun::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('automation_run_id', $runIds)
                ->orWhere(fn (Builder $unmarked) => $unmarked->whereNull('automation_run_id')->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->whereIn('automation_run_id', $runIds)->select('id'))))
            ->when($month !== null, fn (Builder $query) => $query->whereBetween('created_at', [$month?->startOfMonth(), $month?->endOfMonth()]));

        return $turns->exists() ? round((float) $turns->sum(DB::raw('coalesce(cost_usd, 0) + coalesce(recorded_cost_usd, 0)')), 4) : null;
    }
}
