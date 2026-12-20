<?php

namespace App\Services\Automations;

use App\Enums\AutomationTrigger;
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
     * @throws ValidationException when it still has its person, or is not ready to run
     */
    public function adopt(Automation $automation, User $admin): void
    {
        if ($automation->is_active || User::query()->whereKey($automation->created_by_user_id)->exists()) {
            throw ValidationException::withMessages(['automation' => 'This automation still has the person it acts for.']);
        }

        $callTokenHash = $automation->call_token_hash;

        $this->switch->turnOn($automation, $admin, $automation->revision(), $automation->allowed_writes);
        $automation->refresh();

        // Turning on made a new address for a Call automation and handed it back; the adopter never sees it, so the caller outside keeps the one it has.
        if ($callTokenHash !== null && $automation->trigger === AutomationTrigger::Call) {
            $automation->forceFill(['call_token_hash' => $callTokenHash])->save();
        }

        $this->versions->snapshot($automation, $admin, "Adopted by {$admin->name}");
        $automation->refresh();
        $automation->forceFill(['consented_version_id' => $automation->current_version_id, 'last_attended_at' => now()])->save();
    }
}
