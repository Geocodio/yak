<?php

namespace App\Services\Reviews\App;

use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Models\ReviewCopy;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeploymentContainerManager;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The life of the copies: one per person, pull request and side. A request only writes the row and queues the job; the
 * job does the work in the sandbox. The copies have their own few places next to those of the threads and the previews.
 */
class ReviewCopies
{
    /** A page asks for the state every few seconds; one write a minute is enough to know that the copy is used. */
    private const int USED_EVERY_SECONDS = 60;

    /** A copy that waits for a place is started later only while the person still looks at the review. */
    private const int WAITS_FOR_MINUTES = 5;

    public function __construct(
        private readonly DeploymentContainerManager $containers,
        private readonly SandboxCapacity $capacity,
        private readonly RepositoryPeople $people,
    ) {}

    /** A copy needs an address of its own. An install that never set one keeps the placeholder of the config. */
    public static function hasHostname(): bool
    {
        return ! in_array(strtolower((string) config('yak.deployments.hostname_suffix')), ['', 'yak.example.com'], true);
    }

    /** The branch name of a copy. Git allows no colon in a branch, so it never meets a real one. */
    public static function nameFor(int $number, int $userId, string $side): string
    {
        return "review:{$number}:{$userId}:{$side}";
    }

    public function find(User $person, Repository $repository, int $number, string $side = 'head'): ?ReviewCopy
    {
        return ReviewCopy::query()->withoutGlobalScopes()->where('repository_id', $repository->id)->where('branch_name', self::nameFor($number, $person->id, $side))->first();
    }

    /**
     * Gives the person their copy: makes it, wakes it, or leaves a running one alone.
     *
     * @param  'base'|'head'  $side
     */
    public function open(User $person, Repository $repository, int $number, string $side = 'head'): ReviewCopy
    {
        return Cache::lock("review-copy-open:{$repository->id}:{$number}:{$person->id}", 10)->block(5, function () use ($person, $repository, $number, $side): ReviewCopy {
            $copy = $this->find($person, $repository, $number, $side);

            if ($copy === null) {
                $copy = ReviewCopy::query()->create([
                    'repository_id' => $repository->id,
                    'branch_name' => self::nameFor($number, $person->id, $side),
                    'hostname' => $this->newHostname(),
                    'container_name' => 'deploy-' . Str::lower((string) Str::ulid()),
                    // A new setup deletes the earlier template, so also "Before" can only start from the newest one.
                    'template_version' => (int) $repository->current_template_version,
                    'pr_number' => $number,
                    'review_user_id' => $person->id,
                    'review_side' => $side,
                    'last_accessed_at' => now(),
                ]);
                RunReviewCopyJob::dispatch($copy->id, 'start');

                return $copy;
            }

            $this->touch($copy);

            if ($copy->status === DeploymentStatus::Hibernated) {
                $this->wake($copy);
            } elseif ($copy->status === DeploymentStatus::Destroyed || ($copy->status === DeploymentStatus::Failed && ($copy->review_state['code'] ?? null) === 'no_recipe')) {
                // A recipe can have been added since.
                $this->restart($copy);
            }

            return $copy;
        });
    }

    /** A new copy in the place of this one: for new commits, to try again, and with `$keepsCommit` for clean data. */
    public function restart(ReviewCopy $copy, bool $keepsCommit = false): void
    {
        $this->move($copy, DeploymentStatus::Pending, ['failure_reason' => null, 'last_accessed_at' => now(), 'review_state' => ['log_from' => ReviewCopyOutput::mark($copy)], 'current_commit_sha' => $keepsCommit ? $copy->current_commit_sha : null]);
        RunReviewCopyJob::dispatch($copy->id, 'restart');
    }

    /** With `$keepsPlace` a copy that ran until now starts again in its own place, without a wait for the starts of others. */
    public function wake(ReviewCopy $copy, bool $keepsPlace = false): void
    {
        $isMine = ReviewCopy::query()->withoutGlobalScopes()->whereKey($copy->id)->where('status', DeploymentStatus::Hibernated->value)
            ->update(['status' => DeploymentStatus::Pending->value, 'last_accessed_at' => now(), 'updated_at' => now()]) === 1;
        $copy->refresh();

        if ($isMine) {
            $copy->putState(['step' => 'start', 'started_at' => now()->getTimestamp(), 'is_wake' => true, 'keeps_place' => $keepsPlace ? true : null, 'code' => null, 'note' => null, 'log_from' => ReviewCopyOutput::mark($copy)]);
            RunReviewCopyJob::dispatch($copy->id, 'wake');
        }
    }

    public function touch(ReviewCopy $copy): void
    {
        if ($copy->last_accessed_at === null || $copy->last_accessed_at->lt(now()->subSeconds(self::USED_EVERY_SECONDS))) {
            // Past Eloquent, which would also set `updated_at`: the sweep reads there how long a start takes.
            ReviewCopy::query()->withoutGlobalScopes()->whereKey($copy->id)->toBase()->update(['last_accessed_at' => now()]);
            $copy->last_accessed_at = now()->toImmutable();
        }
    }

    /**
     * Takes one of the places for a copy that starts. A full house first puts a copy to sleep that nobody looked at for a
     * while. False when every other copy is in use, or the server has no memory left. With `$forShell` the copy stays failed:
     * only its sandbox starts, for a terminal.
     */
    public function takePlace(ReviewCopy $copy, bool $forShell = false): bool
    {
        return Cache::lock('review-copies:places', 180)->block(170, function () use ($copy, $forShell): bool {
            // A restart can fail before it gets here. Then the copy has no place to keep any more.
            if ($copy->status === DeploymentStatus::Pending && isset($copy->review_state['keeps_place'])) {
                $this->move($copy, DeploymentStatus::Starting);
                $copy->putState(['keeps_place' => null]);

                return true;
            }

            $awake = ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')
                ->where(fn (Builder $query) => $query->whereIn('status', [DeploymentStatus::Starting->value, DeploymentStatus::Running->value])
                    ->orWhere(fn (Builder $restarting) => $restarting->where('status', DeploymentStatus::Pending->value)->whereNotNull('review_state->keeps_place'))
                    ->orWhere(fn (Builder $failed) => $failed->where('status', DeploymentStatus::Failed->value)->whereNotNull('review_state->awake')))
                ->whereKeyNot($copy->id)->oldest('last_accessed_at')->get();

            // A long start holds a worker for up to an hour, so one person cannot take all of the starts either. A sandbox for a
            // terminal starts without its app, so it waits for no start.
            $starting = $awake->where('status', DeploymentStatus::Starting);
            $ownOthers = $starting->where('review_user_id', $copy->review_user_id)->filter(fn (ReviewCopy $other): bool => $other->pr_number !== $copy->pr_number || $other->repository_id !== $copy->repository_id);

            if (! $forShell && ($starting->count() >= ReviewStartLimit::STARTS_AT_ONCE || $ownOthers->count() >= max(1, (int) config('yak.review_app.per_person_cap')))) {
                return false;
            }

            // The person's own review of another pull request goes to sleep first, also when it was used just now.
            $others = $awake->where('review_user_id', $copy->review_user_id)->filter(fn (ReviewCopy $other): bool => $other->pr_number !== $copy->pr_number || $other->repository_id !== $copy->repository_id);

            if ($others->unique(fn (ReviewCopy $other): string => "{$other->repository_id}:{$other->pr_number}")->count() >= max(1, (int) config('yak.review_app.per_person_cap'))) {
                $asleepSoon = $others->filter(fn (ReviewCopy $other): bool => $other->status !== DeploymentStatus::Starting);
                $oldest = $asleepSoon->first();

                // Both sides of that pull request: with one still awake, the person keeps the place.
                foreach ($asleepSoon->where('repository_id', $oldest?->repository_id)->where('pr_number', $oldest?->pr_number) as $side) {
                    if ($this->sleep($side)) {
                        $awake = $awake->except([$side->id]);
                    }
                }
            }

            $graceEnds = now()->subMinutes((int) config('yak.review_app.grace_minutes'));

            while ($awake->count() >= max(1, (int) config('yak.review_app.running_cap'))) {
                $idle = $awake->first(fn (ReviewCopy $other): bool => $other->status !== DeploymentStatus::Starting && $other->lastUsedAt()->lt($graceEnds));

                if ($idle === null || ! $this->sleep($idle)) {
                    return false;
                }

                $awake = $awake->except([$idle->id]);
            }

            if ($this->capacity->ramBelowFloor()) {
                return false;
            }

            $forShell ? $copy->putState(['awake' => now()->getTimestamp()]) : $this->move($copy, DeploymentStatus::Starting);

            return true;
        });
    }

    public function sleep(ReviewCopy $copy): bool
    {
        try {
            $this->containers->stop($copy);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('A review copy did not go to sleep', ['copy' => $copy->id, 'error' => $exception->getMessage()]);

            return false;
        }

        if ($copy->status === DeploymentStatus::Failed) {
            $copy->putState(['awake' => null]);
        } else {
            $this->move($copy, DeploymentStatus::Hibernated);
        }

        return true;
    }

    /** Whether the sandbox runs and nobody used the copy for a while. */
    public function isIdle(ReviewCopy $copy): bool
    {
        return ($copy->status === DeploymentStatus::Running || $copy->runsForShell())
            && $copy->lastUsedAt()->lt(now()->subMinutes((int) config('yak.review_app.idle_minutes')));
    }

    /** Destroys the sandbox and then the row, so a sandbox that stays behind is still known and tried again. */
    public function remove(ReviewCopy $copy): void
    {
        $this->move($copy, DeploymentStatus::Destroying);
        $this->containers->destroy($copy);
        $copy->delete();
    }

    public function removeForPullRequest(Repository $repository, int $number): void
    {
        $this->copiesOf($repository)->where('pr_number', $number)->pluck('id')->each(fn (int $id) => RunReviewCopyJob::dispatch($id, 'remove'));
        ReviewCaseSet::query()->where('repository_id', $repository->id)->where('pr_number', $number)->delete();
    }

    public function removeForRepository(Repository $repository): void
    {
        $this->copiesOf($repository)->pluck('id')->each(fn (int $id) => RunReviewCopyJob::dispatch($id, 'remove'));
    }

    /** New commits change no copy: the page only says that they exist. */
    public function recordNewCommits(Repository $repository, int $number, string $headSha): void
    {
        $this->copiesOf($repository)->where('pr_number', $number)->where('review_side', 'head')->get()->each(fn (ReviewCopy $copy) => $copy->putState(['latest_sha' => $headSha]));
    }

    /**
     * Runs every minute: sleep, removal, a second chance for the copies that wait, and the ones whose job was lost.
     */
    public function sweep(): void
    {
        $all = ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->with(['person', 'repository' => fn ($query) => $query->withoutGlobalScopes()])->get();
        $goesAfter = now()->subHours((int) config('yak.review_app.remove_hours'));
        $isLostAfter = now()->subSeconds(ReviewStartLimit::LOST_SECONDS);

        foreach ($all as $copy) {
            $isOver = $copy->lastUsedAt()->lt($goesAfter) || $copy->status === DeploymentStatus::Destroyed
                || ! $this->people->canSee($copy->person, $copy->repository)
                || ($copy->status === DeploymentStatus::Destroying && $copy->updated_at?->lt($isLostAfter) === true);

            if ($isOver) {
                RunReviewCopyJob::dispatch($copy->id, 'remove');
            } elseif ($this->isIdle($copy)) {
                RunReviewCopyJob::dispatch($copy->id, 'sleep');
            } elseif ($copy->status === DeploymentStatus::Pending && ($copy->review_state['code'] ?? null) === 'waiting' && $copy->lastUsedAt()->gt(now()->subMinutes(self::WAITS_FOR_MINUTES))) {
                RunReviewCopyJob::dispatch($copy->id, $copy->review_state['waits_for'] ?? 'start');
            } elseif ($copy->status === DeploymentStatus::Pending && ($copy->review_state['code'] ?? null) === 'building' && ! app(ReviewBuilds::class)->isUnderWay((int) $copy->review_state['build'])) {
                // The build ended, and the job that it queued for this copy was lost.
                RunReviewCopyJob::dispatch($copy->id, 'start');
            } elseif ($copy->status === DeploymentStatus::Starting && $copy->updated_at?->lt($isLostAfter) === true) {
                $this->fail($copy, 'The start of your copy was interrupted.');
                // Its worker was killed, so nothing stopped the sandbox.
                rescue(fn () => $this->containers->stop($copy));
            }
        }

        $this->failLostWork();
    }

    public function fail(ReviewCopy $copy, string $reason): void
    {
        $this->move($copy, DeploymentStatus::Failed, ['failure_reason' => Str::limit($reason, 2000)]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function move(ReviewCopy $copy, DeploymentStatus $status, array $attributes = []): void
    {
        ReviewCopy::query()->withoutGlobalScopes()->whereKey($copy->id)->update(['status' => $status->value, 'updated_at' => now(), ...$attributes]);
        $copy->refresh();
    }

    /** A set whose task ended without an answer would show "picking" for good. */
    private function failLostWork(): void
    {
        ReviewCaseSet::query()->where('status', 'picking')->where('created_at', '<', now()->subMinutes(10))->get()->each(function (ReviewCaseSet $set): void {
            $task = $set->yak_task_id === null ? null : YakTask::query()->withoutGlobalScopes()->find($set->yak_task_id);

            if ($task === null || ! in_array($task->status->value, TaskStatus::activeValues(), true)) {
                $set->update(['status' => 'failed', 'error' => 'Yak stopped before the cases were ready.']);
            }
        });
    }

    /**
     * @return Builder<ReviewCopy>
     */
    private function copiesOf(Repository $repository): Builder
    {
        return ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->where('repository_id', $repository->id);
    }

    /** The shape of a thread's preview host, so the proxy serves a copy with the same frame and note rules. */
    private function newHostname(): string
    {
        $suffix = strtolower((string) config('yak.deployments.hostname_suffix'));

        do {
            $host = 't-' . Str::lower(Str::random(10)) . '.' . $suffix;
        } while (BranchDeployment::withoutGlobalScopes()->where('hostname', $host)->exists() || Thread::withoutGlobalScopes()->where('preview_hostname', $host)->exists());

        return $host;
    }
}
