<?php

namespace App\Http\Resources;

use App\Models\ActionRun;
use App\Models\User;

/**
 * The settings actions a person started lately (account checks, connection checks, skill installs, OAuth
 * connects), keyed by run kind, newest run per kind. Settings pages and the app layout read it to show
 * "Checking…", "Connecting…" and Retry without a prop of their own.
 */
final class UserActionRunsData
{
    public const RECENT_MINUTES = 30;

    /**
     * @return array<string, array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}>
     */
    public static function for(User $user): array
    {
        $runs = ActionRun::query()
            ->where('subject_type', $user->getMorphClass())
            ->where('subject_id', $user->id)
            ->where('created_at', '>=', now()->subMinutes(self::RECENT_MINUTES))
            ->orderBy('id')
            ->get()
            ->filter(fn (ActionRun $run): bool => $run->isRepositoryOpenTo($user, $user));

        $byKind = [];

        foreach ($runs as $run) {
            $byKind[$run->kind] = ActionRunData::for($run);
        }

        return $byKind;
    }
}
