<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\User;
use Carbon\CarbonImmutable;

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
        return null;
    }

    /**
     * @param  CarbonImmutable  $month  any moment of the month
     * @return float|null dollars; null while nothing is known
     */
    public function forMonth(Automation $automation, CarbonImmutable $month): ?float
    {
        return null;
    }

    /**
     * Cost is for the person it acts for and for admins only.
     */
    public function visibleTo(User $user, Automation $automation): bool
    {
        return $user->isAdmin() || $automation->created_by_user_id === $user->id;
    }
}
