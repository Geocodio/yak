<?php

namespace App\Http\Concerns;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use Illuminate\Http\Request;

/**
 * The checks every automation endpoint starts with, the same as those of the automations controller.
 */
trait AuthorizesAutomation
{
    protected function automationUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Whoever may see the automation may read it; a private one is open only to the person it acts for.
     */
    protected function authorizeRead(Request $request, Automation $automation): User
    {
        $user = $this->automationUser($request);
        $access = app(AutomationAccess::class);
        abort_unless($access->visibleTo(Automation::query()->whereKey($automation->id), $user)->exists(), 404);
        abort_unless($access->mayReadDetails($automation, $user), 403);

        return $user;
    }

    /**
     * Whoever may change the automation: its person, and an admin for one that is not private.
     */
    protected function authorizeChange(Request $request, Automation $automation): User
    {
        $user = $this->authorizeRead($request, $automation);
        abort_unless(app(AutomationAccess::class)->canChange($automation, $user), 403);

        return $user;
    }

    /**
     * What a run left behind belongs to the repository it worked in: for a person who cannot open that one, it is not there.
     */
    protected function authorizeRun(User $user, ?AutomationRun $run): void
    {
        abort_unless(app(AutomationAccess::class)->mayOpenRepository($user, $run?->repository), 404);
    }
}
