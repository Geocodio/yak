<?php

namespace App\Policies;

use App\Models\ClaudeAccount;
use App\Models\User;

class ClaudeAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user, bool $system = false): bool
    {
        return ! $system || $user->isAdmin();
    }

    /** A person manages their own accounts; only an admin manages the Yak-owned ones. */
    public function manage(User $user, ClaudeAccount $account): bool
    {
        return $account->isSystem() ? $user->isAdmin() : $account->owner_user_id === $user->id;
    }

    /** Reviews, observations and setup are work of the whole team. */
    public function routeTeamWork(User $user): bool
    {
        return $user->isAdmin();
    }
}
