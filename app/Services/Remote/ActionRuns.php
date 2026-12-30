<?php

namespace App\Services\Remote;

use App\Models\ActionRun;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Starts and finds {@see ActionRun}s. A request starts a run and queues the job that does the work.
 */
final class ActionRuns
{
    /**
     * The pending run of this kind on this subject, or a new one. A second click joins the first run, also from
     * another tab: the check and the insert happen under a lock on the subject and kind. A pending run is
     * replaced only when it is silent for longer than its job's timeout, so the old job is gone by then.
     *
     * @param  array<string, mixed>  $result  stored on a run that is created, not on one that is joined
     */
    public static function start(Model $subject, string $kind, ?User $by = null, array $result = []): ActionRun
    {
        $lockKey = 'action-run-start:' . md5($subject->getMorphClass() . ':' . $subject->getKey() . ':' . $kind);

        return Cache::lock($lockKey, 10)->block(5, function () use ($subject, $kind, $by, $result): ActionRun {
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
                'result' => $result === [] ? null : $result,
                'started_by_user_id' => $by?->id,
                'heartbeat_at' => now(),
            ]);
            $run->notifyAudience();

            return $run;
        });
    }

    /**
     * Starts the run and queues its job, once: a click that joins a pending run queues nothing.
     *
     * @param  Closure(ActionRun): mixed  $dispatch  queues the job for the run it is given
     * @param  array<string, mixed>  $result  stored on a run that is created
     */
    public static function startAndDispatch(Model $subject, string $kind, ?User $by, Closure $dispatch, array $result = []): ActionRun
    {
        $run = self::start($subject, $kind, $by, $result);

        if ($run->wasRecentlyCreated) {
            $dispatch($run);
        }

        // The page that asked learns which run is its own, so it reports the outcome even when the job finished before the page loaded again.
        if (request()->hasSession()) {
            request()->session()->flash('startedRunId', $run->id);
        }

        return $run;
    }

    /**
     * Starts a run on each of many subjects with a fixed number of queries. It tells no open page: the job does that
     * for each run it works on. The caller leaves out the subjects that have a live run.
     *
     * @param  class-string<Model>  $subjectClass
     * @param  list<int>  $subjectIds
     * @return list<int> the ids of the runs
     */
    public static function startMany(string $subjectClass, array $subjectIds, string $kind, User $by): array
    {
        $subjectType = (new $subjectClass)->getMorphClass();
        $pending = fn (): Builder => ActionRun::query()->where('subject_type', $subjectType)->whereIn('subject_id', $subjectIds)->where('kind', $kind)->where('status', 'pending');

        $pending()->update(['status' => 'failed', 'message' => 'Yak stopped hearing from this job. Try again.', 'finished_at' => now()]);
        ActionRun::query()->insert(array_map(fn (int $subjectId): array => [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'kind' => $kind,
            'status' => 'pending',
            'started_by_user_id' => $by->id,
            'heartbeat_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $subjectIds));

        return array_values(array_map(intval(...), $pending()->orderBy('id')->pluck('id')->all()));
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
