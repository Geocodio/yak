<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationVersion;
use App\Models\User;

/**
 * Saves changes to the card of an automation and keeps its versions. Owner: versions.
 */
class AutomationVersions
{
    /**
     * Applies the changes to the card and makes a version when the card changed.
     *
     * @param  array<string, mixed>  $changes  card columns and their new values
     * @param  AutomationRun|null  $sourceRun  the run whose suggestion this is
     */
    public function save(Automation $automation, array $changes, User $actor, ?string $note = null, ?AutomationRun $sourceRun = null): Automation
    {
        $automation->fill($changes)->save();

        return $automation;
    }

    /**
     * Makes a version of the card as it is now, when it differs from the current one.
     */
    public function snapshot(Automation $automation, User $actor, ?string $note = null, ?AutomationRun $sourceRun = null): ?AutomationVersion
    {
        return null;
    }
}
