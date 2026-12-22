<?php

namespace App\Services\CoOwner;

use App\Channels\GitHub\AppService;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Models\AutomationRun;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ConcernCheck;
use App\Services\TaskLogger;
use App\Services\Threads\ThreadRequesters;
use App\Support\ApprovalFloor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Holds a risky change on an enforced repository before its pull request
 * opens. Every failure holds: the gate never opens a PR it could not judge.
 */
class CoOwnerGate
{
    private const LISTING_CAP = 300;

    public const int EXPIRY_DAYS = 7;

    /** Work that Yak starts by itself: no person asked, so there is nobody whose access could be too low. */
    private const EXEMPT_SOURCES = ['sentry', 'flaky-test', 'ci-failure', 'preview-repair'];

    public function __construct(
        private AppService $github,
        private TaskRequester $requesters,
        private GitHubWriteAccess $writeAccess,
        private CoOwnerResolver $resolver,
        private ConcernCheck $concernCheck,
    ) {}

    /**
     * Returns null when the change may open its PR, or the request that now
     * holds the task. A task that is already held gets its existing request.
     * `$branch` names the branch to judge when the change is not the task's own,
     * as for a repository that joined a thread working in the workspace. A change on another branch is exempt by the
     * task's mode and source only when `$isTaskExemptionApplied` says so; it defaults to false for a given branch. `$threadRepositoryId` marks the row
     * whose branch is judged, in the write that creates the request.
     */
    public function hold(YakTask $task, Repository $repository, ?string $branch = null, ?bool $isTaskExemptionApplied = null, ?int $threadRepositoryId = null): ?CoOwnerRequest
    {
        $judged = $task;

        if ($branch !== null) {
            $judged = $task->replicate();
            $judged->forceFill(['id' => $task->id, 'branch_name' => $branch]);
        }

        // A repository that joined a thread is judged on its own branch, so the task's mode and source never exempt it.
        $isExempt = ($isTaskExemptionApplied ?? $branch === null) && $this->isExempt($judged);
        $people = $isExempt && ! $this->isSetupOrReview($judged) ? $this->peopleBehind($judged) : [];
        $isExempt = $isExempt && $people === [];

        try {
            if ($repository->settings()->coOwnerGateMode() !== 'enforce') {
                return $this->passed($task);
            }

            $existing = $this->existingRequest($task);
            if ($existing !== null) {
                return $existing;
            }

            if ($isExempt) {
                $outcome = $this->judgeExempt($judged, $repository);
                if ($outcome === null) {
                    return $this->passed($task);
                }

                return $this->createRequest($task, $repository, $outcome, $threadRepositoryId);
            }

            if ($people !== [] ? $this->allHaveWriteAccess($people, $repository) : $this->requestersHaveWriteAccess($judged, $repository)) {
                // Outsiders can shape the text that started this work, so Yak's own config files are held whoever asked.
                $outcome = $this->startedFromOutsideText($judged) ? $this->judgeExempt($judged, $repository) : null;

                return $outcome === null ? $this->passed($task) : $this->createRequest($task, $repository, $outcome, $threadRepositoryId);
            }

            $outcome = $this->judge($judged, $repository);
            if ($outcome === null) {
                return $this->passed($task);
            }
        } catch (Throwable $exception) {
            report($exception);
            $outcome = $this->outcome(['gate_error'], false);
        }

        return $this->createRequest($task, $repository, $outcome, $threadRepositoryId);
    }

    /**
     * A thread's change passes on write access only when the person who started the conversation and everyone who
     * asked anywhere in the thread family, without a time cut-off, is a Yak user with write access; any other task
     * is judged by its original requester. Each person is checked once. A thread is read past the visibility scope;
     * a task whose thread row cannot be read does not pass.
     */
    public function requestersHaveWriteAccess(YakTask $task, Repository $repository): bool
    {
        $starter = $this->requesters->for($task);
        $checked = [];
        $hasAccess = function (?User $user) use ($repository, &$checked): bool {
            return $user !== null && ($checked[$user->id] ??= $this->writeAccess->hasWriteAccess($repository, $user));
        };

        if (! $hasAccess($starter)) {
            return false;
        }

        if ($task->thread_id === null) {
            return true;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        if ($thread === null) {
            return false;
        }

        $requesters = app(ThreadRequesters::class)->everyoneWhoAskedIn($thread);

        return $requesters->isNotEmpty()
            && $requesters->every(fn (array $requester): bool => $hasAccess($requester['user']));
    }

    /**
     * The change passes the gate: a Pending request left over from an earlier hold is closed unless the task is still held.
     */
    private function passed(YakTask $task): null
    {
        if (! CoOwnerRequest::where('task_id', $task->id)->where('status', CoOwnerRequestStatus::Pending)->exists()) {
            return null;
        }

        DB::transaction(function () use ($task): void {
            $locked = YakTask::whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== TaskStatus::AwaitingCoOwner) {
                CoOwnerRequest::where('task_id', $locked->id)->where('status', CoOwnerRequestStatus::Pending)
                    ->update(['status' => CoOwnerRequestStatus::Superseded, 'decided_at' => now()]);
            }
        });

        return null;
    }

    /**
     * The people who asked in a thread that Yak started by itself: from then on the change is theirs too. Null stands for
     * somebody whom Yak cannot match to a person.
     *
     * @return list<User|null>
     */
    private function peopleBehind(YakTask $task): array
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        return $thread === null ? [] : array_values(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread, countsAlerts: false)->map(fn (array $requester): ?User => $requester['user'])->all());
    }

    /**
     * An alert, a failed check, or the run of an automation that a call or an event started with a text of its own.
     */
    private function startedFromOutsideText(YakTask $task): bool
    {
        if (in_array($task->source, self::EXEMPT_SOURCES, true)) {
            return true;
        }

        $runId = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id)?->rootThread()->automation_run_id;

        return $runId !== null && AutomationRun::query()->whereKey($runId)->whereNotNull('payload')->exists();
    }

    /**
     * @param  list<User|null>  $people
     */
    private function allHaveWriteAccess(array $people, Repository $repository): bool
    {
        return array_all($people, fn (?User $person): bool => $person !== null && $this->writeAccess->hasWriteAccess($repository, $person));
    }

    private function isSetupOrReview(YakTask $task): bool
    {
        return in_array($task->mode, [TaskMode::Setup, TaskMode::Review], true);
    }

    /**
     * Research is not exempt: it reaches the gate only once its thread has commits to publish.
     */
    public function isExempt(YakTask $task): bool
    {
        return $this->isSetupOrReview($task)
            || in_array($task->source, self::EXEMPT_SOURCES, true);
    }

    /**
     * Exempt tasks skip the concern and requester checks, but a change to the
     * config floor paths is always held, and so is a compare that fails.
     *
     * @return array<string, mixed>|null
     */
    private function judgeExempt(YakTask $task, Repository $repository): ?array
    {
        $changed = $this->compare($task, $repository);

        if ($changed === null) {
            return $this->outcome(['compare_failed'], true);
        }

        if (count($changed) >= self::LISTING_CAP) {
            return $this->outcome(['listing'], true, changed: $changed, isEverythingHeld: true);
        }

        $floorPaths = ApprovalFloor::heldPaths($changed, (array) config('yak.pr_review.config_floor_paths', []));

        if ($floorPaths === []) {
            return null;
        }

        return $this->outcome(['floor'], true, changed: $changed, isHeldByPath: $this->heldByPath($changed, $floorPaths));
    }

    /**
     * @param  list<array<string, mixed>>  $changed
     * @param  list<string>  $floorPaths
     * @return array<string, bool>
     */
    private function heldByPath(array $changed, array $floorPaths): array
    {
        $isHeldByPath = [];
        foreach ($changed as $file) {
            $isHeldByPath[(string) ($file['filename'] ?? '')] = in_array($file['filename'] ?? null, $floorPaths, true)
                || in_array($file['previous_filename'] ?? null, $floorPaths, true);
        }

        return $isHeldByPath;
    }

    /**
     * @return list<array<string, mixed>>|null null when the compare failed
     */
    private function compare(YakTask $task, Repository $repository): ?array
    {
        try {
            return $this->github->compareFilesOrFail((int) config('yak.channels.github.installation_id'), (string) $repository->github_full_name, (string) $repository->default_branch, (string) $task->branch_name);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function existingRequest(YakTask $task): ?CoOwnerRequest
    {
        if ($task->status === TaskStatus::AwaitingCoOwner) {
            return CoOwnerRequest::where('task_id', $task->id)->where('status', CoOwnerRequestStatus::Pending)->latest('id')->first()
                ?? CoOwnerRequest::where('task_id', $task->id)->latest('id')->first();
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null null when the change passes
     */
    private function judge(YakTask $task, Repository $repository): ?array
    {
        $changed = $this->compare($task, $repository);

        if ($changed === null) {
            return $this->outcome(['compare_failed'], true);
        }

        $settings = $repository->settings();
        $concerns = $settings->concerns();

        if ($concerns === null) {
            return $this->outcome(['no_profile'], true, changed: $changed, isEverythingHeld: true);
        }

        return $this->judgeByConcerns($concerns, $changed);
    }

    /**
     * Floor paths are held per path. Otherwise any touched concern, an unsure
     * classifier or a classifier failure holds every file, whatever the
     * concern's approval tier. An empty concern list never calls the classifier.
     *
     * @param  list<array{name: string, approval: string, description: string}>  $concerns
     * @param  list<array<string, mixed>>  $changed
     * @return array<string, mixed>|null
     */
    private function judgeByConcerns(array $concerns, array $changed): ?array
    {
        if (count($changed) >= self::LISTING_CAP) {
            return $this->outcome(['listing'], true, changed: $changed, isEverythingHeld: true);
        }

        $floorPaths = ApprovalFloor::heldPaths($changed);

        if ($floorPaths !== []) {
            return $this->outcome(['floor'], true, changed: $changed, isHeldByPath: $this->heldByPath($changed, $floorPaths));
        }

        if ($concerns === []) {
            return null;
        }

        $result = $this->concernCheck->check($concerns, $changed);

        if ($result->isClear()) {
            return null;
        }

        $paths = array_map(fn (array $file): string => (string) ($file['filename'] ?? ''), $changed);
        $matchedAreas = array_map(fn (array $touched): array => [
            'name' => $touched['name'],
            'risk' => 'critical',
            'rationale' => Str::limit($touched['evidence'], 297),
            'paths' => $paths,
        ], $result->touchedConcerns);

        return $this->outcome(['concern'], true, changed: $changed, isEverythingHeld: true, matchedAreas: $matchedAreas);
    }

    /**
     * @param  list<string>  $reasons
     * @param  list<array<string, mixed>>  $changed
     * @param  array<string, bool>  $isHeldByPath
     * @param  list<array<string, mixed>>  $matchedAreas
     * @return array<string, mixed>
     */
    private function outcome(array $reasons, bool $isAsking, array $changed = [], array $isHeldByPath = [], bool $isEverythingHeld = false, array $matchedAreas = []): array
    {
        $files = [];
        foreach ($changed as $file) {
            $path = (string) ($file['filename'] ?? '');
            $files[] = [
                'path' => $path,
                'previousPath' => isset($file['previous_filename']) ? (string) $file['previous_filename'] : null,
                'status' => match ((string) ($file['status'] ?? '')) {
                    'added' => 'new',
                    'removed' => 'removed',
                    'renamed' => 'renamed',
                    default => 'modified',
                },
                'additions' => (int) ($file['additions'] ?? 0),
                'deletions' => (int) ($file['deletions'] ?? 0),
                'isHeld' => $isEverythingHeld || ($isHeldByPath[$path] ?? false),
            ];
        }

        return [
            'reasons' => $reasons,
            'isAsking' => $isAsking,
            'files' => $files,
            'matchedAreas' => $matchedAreas,
        ];
    }

    /**
     * @param  array<string, mixed>  $outcome
     */
    private function createRequest(YakTask $task, Repository $repository, array $outcome, ?int $threadRepositoryId = null): CoOwnerRequest
    {
        $users = [];
        $attempts = [];

        if ($outcome['isAsking']) {
            try {
                $resolved = $this->resolver->resolve($repository, $task);
                $users = $resolved['users'];
                $attempts = $resolved['attempts'];
            } catch (Throwable $exception) {
                report($exception);
                $attempts[] = ['entry' => 'owners', 'kind' => 'codeowners', 'outcome' => 'error'];
            }
        }

        $settings = $repository->settings();
        $hasConcernsFile = $settings->concerns() !== null;
        $isCreated = false;
        $request = DB::transaction(function () use ($task, $repository, $outcome, $users, $attempts, $settings, $hasConcernsFile, $threadRepositoryId, &$isCreated): CoOwnerRequest {
            $locked = YakTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            $existing = $this->existingRequest($locked);

            if ($existing !== null) {
                return $existing;
            }

            // A Pending request on a task that is no longer held is stale. The freshly locked status decides, so a concurrent run's new hold is never superseded.
            CoOwnerRequest::where('task_id', $locked->id)->where('status', CoOwnerRequestStatus::Pending)
                ->update(['status' => CoOwnerRequestStatus::Superseded, 'decided_at' => now()]);

            $isCreated = true;
            $files = $outcome['files'];
            $request = CoOwnerRequest::create([
                'task_id' => $locked->id,
                'root_task_id' => $locked->rootTask()->id,
                'repository_id' => $repository->id,
                'thread_repository_id' => $threadRepositoryId,
                'status' => CoOwnerRequestStatus::Pending,
                'profile_source' => $hasConcernsFile ? 'file' : 'none',
                'profile_commit_sha' => $hasConcernsFile ? $settings->snapshot->commitSha : null,
                'matched_areas' => $outcome['matchedAreas'],
                'hold_reasons' => $outcome['reasons'],
                'changed_files' => $files,
                'additions' => array_sum(array_column($files, 'additions')),
                'deletions' => array_sum(array_column($files, 'deletions')),
                'file_count' => count($files),
                'asked_user_ids' => array_map(fn ($user): int => $user->id, $users),
                'ask_attempts' => $attempts,
                'direct_messages' => [],
                'notified_areas' => [],
                'held_at' => now(),
                'expires_at' => now()->addDays(self::EXPIRY_DAYS),
            ]);

            // A finished task (as in the workspace) cannot move through the state machine, so the hold is written directly.
            if ($locked->status->canTransitionTo(TaskStatus::AwaitingCoOwner)) {
                $locked->update(['status' => TaskStatus::AwaitingCoOwner]);
            } else {
                YakTask::whereKey($locked->id)->update(['status' => TaskStatus::AwaitingCoOwner->value, 'completed_at' => null]);
            }

            TaskLogger::info($locked, 'CI passed, held for co-owner', ['co_owner_request_id' => $request->id, 'hold_reasons' => $outcome['reasons']]);

            return $request;
        });

        $task->refresh();

        if ($isCreated) {
            try {
                SendCoOwnerMessagesJob::dispatch($request, 'held');
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $request;
    }
}
