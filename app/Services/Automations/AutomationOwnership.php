<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * What happens to an automation when the person it acts for leaves, and how an admin takes it over.
 */
class AutomationOwnership
{
    public function __construct(
        private readonly AutomationNotice $notice,
        private readonly AutomationSwitch $switch,
        private readonly AutomationVersions $versions,
    ) {}

    /**
     * Pauses what the person ran and tells the admins. Call it before the person is removed. A private automation is
     * paused without a word to anyone else: nobody but its person may know that it exists.
     */
    public function ownerLeaves(User $owner): void
    {
        $reason = "{$owner->name} left, and it acts in their name. An admin can adopt it.";

        foreach (Automation::query()->where('created_by_user_id', $owner->id)->where('is_active', true)->get() as $automation) {
            $automation->forceFill(['is_active' => false, 'paused_reason' => $reason, 'next_run_at' => null])->save();

            if ($automation->is_private) {
                continue;
            }

            foreach (User::query()->where('is_admin', true)->whereKeyNot($owner->id)->get() as $admin) {
                $this->notice->tellUser($admin, $automation, "paused. {$reason}");
            }
        }
    }

    /**
     * An admin takes the automation over: it is turned on in their name, as a new consented version.
     *
     * @return string|null the new call address token of a Call automation, for the admin to pass on to the caller
     *
     * @throws ValidationException when it still has its person, or is not ready to run
     */
    public function adopt(Automation $automation, User $admin, bool $mayIssueCallAddress = true): ?string
    {
        // A built-in acts for nobody by design, so there is nothing to take over.
        if ($automation->built_in !== null) {
            throw ValidationException::withMessages(['automation' => 'An automation that Yak ships acts for nobody, so it cannot be adopted.']);
        }

        if ($automation->is_active || User::query()->whereKey($automation->created_by_user_id)->exists()) {
            throw ValidationException::withMessages(['automation' => 'This automation still has the person it acts for.']);
        }

        // A Call automation gets a new address: the person who left knew the old one, and it would now act for the admin.
        $token = $this->switch->turnOn($automation, $admin, $automation->revision(), $automation->allowed_writes, $mayIssueCallAddress);
        $automation->refresh();
        $this->versions->snapshot($automation, $admin, "Adopted by {$admin->name}");
        $automation->refresh();
        $automation->forceFill(['consented_version_id' => $automation->current_version_id, 'last_attended_at' => now()])->save();

        return $token;
    }
}
