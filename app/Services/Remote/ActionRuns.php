<?php

namespace App\Services\Remote;

use App\Models\ActionRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Starts and finds {@see ActionRun}s. A request starts a run and queues the job that does the work.
 */
final class ActionRuns
{
    /**
     * The pending run of this kind on this subject, or a new one. A second click joins the first run.
     */
    public static function start(Model $subject, string $kind, ?User $by = null): ActionRun
    {
        $pending = self::query($subject, $kind)->where('status', 'pending')->latest('id')->first();

        if ($pending !== null && ! $pending->isStale()) {
            return $pending;
        }

        $pending?->fail('Yak stopped hearing from this job. Try again.');

        $run = ActionRun::create([
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'kind' => $kind,
            'status' => 'pending',
            'started_by_user_id' => $by?->id,
            'heartbeat_at' => now(),
        ]);
        $run->notifyAudience();

        return $run;
    }

    public static function latest(Model $subject, string $kind): ?ActionRun
    {
        return self::query($subject, $kind)->latest('id')->first();
    }

    /**
     * @return Builder<ActionRun>
     */
    private static function query(Model $subject, string $kind): Builder
    {
        return ActionRun::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('kind', $kind);
    }
}
