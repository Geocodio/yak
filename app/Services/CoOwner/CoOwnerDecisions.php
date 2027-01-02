<?php

namespace App\Services\CoOwner;

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubIssue;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Devices\ShortLockWait;
use App\Services\FollowUpTaskFactory;
use App\Services\PullRequestFinisher;
use App\Services\TaskLogger;
use App\Services\Threads\Repos\JoinedRepositoryGate;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Resolves a held change. Every decision locks the task row, then the request
 * row (the same order everywhere), and applies only while the request is
 * still Pending, so the first of two racing decisions wins. Nothing holds a
 * lock across a GitHub call.
 */
class CoOwnerDecisions
{
    public function __construct(
        private GitHubWriteAccess $writeAccess,
        private TaskRequester $requesters,
        private AppService $github,
        private FollowUpTaskFactory $followUps,
        private PullRequestFinisher $finisher,
    ) {}

    /**
     * Opens the PR once a co-owner with write access approves. With `$keepsApprovalOnOutage` a GitHub outage (no answer,
     * a timeout or a 5xx) leaves the approval standing and throws `GITHUB_UNREACHABLE`; approving again by the same
     * person then goes on to open the PR. Any other failure puts the request back to Pending.
     */
    public function approve(CoOwnerRequest $request, User $approver, bool $isTimeBounded = false, bool $keepsApprovalOnOutage = false): YakTask
    {
        $repository = $this->repositoryFor($request);
        $this->requireWriteAccess($repository, $approver, $isTimeBounded);

        $previousResponsible = [null, null];
        $isResuming = $keepsApprovalOnOutage
            && $request->status === CoOwnerRequestStatus::Approved
            && $request->decided_by_user_id === $approver->id
            && YakTask::whereKey($request->task_id)->whereNull('pr_url')->exists();

        $task = $isResuming
            ? YakTask::findOrFail($request->task_id)
            : $this->claim($request, $approver, CoOwnerRequestStatus::Approved, function (YakTask $task) use ($approver, &$previousResponsible): void {
                $previousResponsible = [$task->responsible_user_id, $task->responsible_name];
                $task->update(['responsible_user_id' => $approver->id, 'responsible_name' => $approver->name]);
            }, $isTimeBounded);

        $request->refresh();
        $previousPrUrl = $task->pr_url;
        $rowIdsToJudgeAgain = [];

        try {
            $isLargeChange = $request->additions + $request->deletions > $repository->settings()->largeChangeLines();
            $rowIdsToJudgeAgain = $this->openApprovedPullRequest($task, $repository, $isLargeChange, $request);
            $task->refresh();
        } catch (Throwable $exception) {
            // The approval stands only when this call saved a new PR URL.
            $currentPrUrl = YakTask::whereKey($task->id)->value('pr_url');
            if ($currentPrUrl === null || $currentPrUrl === $previousPrUrl) {
                if ($keepsApprovalOnOutage && self::isOutage($exception)) {
                    throw CoOwnerDecisionException::githubUnreachable();
                }

                $this->revertApproval($request, $task, $approver, $previousResponsible);

                throw $exception instanceof RequestException
                    ? CoOwnerDecisionException::githubFailed($exception->response->status(), (string) ($exception->response->json('message') ?? $exception->getMessage()))
                    : CoOwnerDecisionException::githubFailed(null, $exception->getMessage());
            }

            report($exception);
            $task->refresh();
        }

        $this->finisher->finish($task, "Approved by {$approver->name}. ");
        $this->announce($request);

        foreach ($rowIdsToJudgeAgain as $rowId) {
            OpenRepositoryPullRequestJob::dispatch($rowId);
        }

        return $task;
    }

    private static function isOutage(Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof RequestException && $exception->response->status() >= 500);
    }

    /**
     * A repository that joined the thread opens its own pull request, and only while its branch is still the commit
     * that was judged. Returns the rows without a pull request that must go through the gate again.
     *
     * @return list<int>
     */
    private function openApprovedPullRequest(YakTask $task, Repository $repository, bool $isLargeChange, CoOwnerRequest $request): array
    {
        // A request made through the gate of a row publishes that row, on the branch the gate judged.
        if ($request->thread_repository_id !== null) {
            $row = ThreadRepository::query()->find($request->thread_repository_id);

            if ($row === null) {
                return [];
            }

            if (! app(JoinedRepositoryGate::class)->isStillJudged($request, $row, $repository)) {
                return [$row->id];
            }

            OpenRepositoryPullRequestJob::dispatchSync($row->id, isApprovedByCoOwner: true);

            return [];
        }

        if ($task->repo === $repository->slug) {
            CreatePullRequestJob::dispatchSync($task, $isLargeChange, $request);

            return [];
        }

        $rowIdsToJudgeAgain = [];
        $gate = app(JoinedRepositoryGate::class);
        $rows = ThreadRepository::query()->where('thread_id', $task->thread_id)->whereNull('pull_request_url')->get()->filter(fn (ThreadRepository $row): bool => $gate->appliesTo($row));

        foreach ($rows as $row) {
            if ($gate->isStillJudged($request, $row, $repository)) {
                OpenRepositoryPullRequestJob::dispatchSync($row->id, isApprovedByCoOwner: true);
            } else {
                $rowIdsToJudgeAgain[] = $row->id;
            }
        }

        return $rowIdsToJudgeAgain;
    }

    /**
     * Sends the feedback back as a follow-up; the follow-up goes through the gate again.
     */
    public function requestChanges(CoOwnerRequest $request, User $user, string $feedback, bool $isTimeBounded = false): YakTask
    {
        $this->requireWriteAccess($this->repositoryFor($request), $user, $isTimeBounded);

        $followUp = null;
        $this->claim($request, $user, CoOwnerRequestStatus::ChangesRequested, function (YakTask $task) use ($request, $user, $feedback, &$followUp): void {
            $request->update(['feedback' => $feedback]);
            // The issue that asked for the work hears about its pull request, which only this follow-up opens.
            $channelCard = GitHubIssue::answeredOn($task) === null ? null : $task->channel_card;
            $followUp = $this->followUps->create($task, $feedback, (string) $task->source, $user->name, replier: $user, channelCard: $channelCard);

            if ($followUp === null) {
                throw CoOwnerDecisionException::alreadyResolved();
            }
        }, $isTimeBounded);

        $this->announce($request);

        /** @var YakTask $followUp */
        return $followUp;
    }

    public function reject(CoOwnerRequest $request, User $user, bool $isTimeBounded = false): void
    {
        $this->requireWriteAccess($this->repositoryFor($request), $user, $isTimeBounded);
        $this->end($request, CoOwnerRequestStatus::Rejected, $user, $isTimeBounded);
    }

    public function withdraw(CoOwnerRequest $request, User $requester, bool $isTimeBounded = false): void
    {
        $task = YakTask::findOrFail($request->task_id);

        if ($this->requesters->decider($task)?->is($requester) !== true) {
            throw CoOwnerDecisionException::notRequester();
        }

        $this->end($request, CoOwnerRequestStatus::Withdrawn, $requester, $isTimeBounded);
    }

    /**
     * A requester with no Yak account withdraws by the Slack identity the task was created from.
     */
    public function withdrawFromSlack(CoOwnerRequest $request, string $slackUserId): void
    {
        $task = YakTask::findOrFail($request->task_id);

        if ($task->started_by_user_id !== null || $task->slack_user_id === null || $task->slack_user_id !== $slackUserId) {
            throw CoOwnerDecisionException::notRequester();
        }

        $this->end($request, CoOwnerRequestStatus::Withdrawn, null);
    }

    /**
     * A stop in Linear ends the held conversation as a withdraw by the system.
     */
    public function withdrawForStop(YakTask $heldTask): void
    {
        $request = $heldTask->openCoOwnerRequest();

        if ($request === null) {
            throw CoOwnerDecisionException::alreadyResolved();
        }

        $this->end($request, CoOwnerRequestStatus::Withdrawn, null);
    }

    /**
     * The branch stays: the work is still there for a later decision.
     */
    public function expire(CoOwnerRequest $request): void
    {
        $this->claim($request, null, CoOwnerRequestStatus::Expired, function (YakTask $task): void {
            $task->update(['status' => TaskStatus::Expired, 'completed_at' => now()]);
        });

        $this->announce($request);
    }

    /**
     * A follow-up started on a held task: close the open request, if any, and
     * let the task rest as Success with no PR.
     */
    public function supersede(YakTask $heldTask): void
    {
        $this->closeHold($heldTask, TaskStatus::Success);
    }

    /**
     * New commits landed on a held task: the open request no longer matches the
     * code, so it is closed and the task waits on CI again. The CI result runs
     * the gate, which opens a new request when one is still needed.
     */
    public function reopenForCi(YakTask $heldTask): void
    {
        $this->closeHold($heldTask, TaskStatus::AwaitingCi);
    }

    private function closeHold(YakTask $heldTask, TaskStatus $next): void
    {
        $request = null;

        DB::transaction(function () use ($heldTask, $next, &$request): void {
            $task = YakTask::whereKey($heldTask->id)->lockForUpdate()->firstOrFail();

            if ($task->status !== TaskStatus::AwaitingCoOwner) {
                return;
            }

            // An approval in flight finishes on its own; leave the task alone.
            if (CoOwnerRequest::where('task_id', $task->id)->where('status', CoOwnerRequestStatus::Approved)->exists()) {
                return;
            }

            $request = CoOwnerRequest::where('task_id', $task->id)->where('status', CoOwnerRequestStatus::Pending)->lockForUpdate()->latest('id')->first();
            $request?->update(['status' => CoOwnerRequestStatus::Superseded, 'decided_at' => now()]);
            $task->update($next === TaskStatus::Success ? ['status' => $next, 'completed_at' => now()] : ['status' => $next]);
            $heldTask->refresh();
        });

        if ($request !== null) {
            $this->announce($request);
        }
    }

    /** Reject and withdraw: the task is cancelled and its branch deleted. */
    private function end(CoOwnerRequest $request, CoOwnerRequestStatus $status, ?User $by, bool $isTimeBounded = false): void
    {
        $task = $this->claim($request, $by, $status, function (YakTask $task): void {
            $task->update(['status' => TaskStatus::Cancelled, 'completed_at' => now()]);
        }, $isTimeBounded);

        $this->deleteBranch($request, $task);
        $this->announce($request);
    }

    /**
     * Marks a Pending request resolved under the locks and runs $apply on the
     * locked task, all in one transaction. A time-bounded claim waits at most
     * five seconds for the locks and then answers 503.
     *
     * @param  Closure(YakTask): void  $apply
     */
    private function claim(CoOwnerRequest $request, ?User $by, CoOwnerRequestStatus $status, Closure $apply, bool $isTimeBounded = false): YakTask
    {
        $resolve = function () use ($request, $by, $status, $apply): YakTask {
            $task = YakTask::whereKey($request->task_id)->lockForUpdate()->firstOrFail();
            $locked = CoOwnerRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CoOwnerRequestStatus::Pending || $task->status !== TaskStatus::AwaitingCoOwner) {
                throw CoOwnerDecisionException::alreadyResolved();
            }

            $locked->update(['status' => $status, 'decided_by_user_id' => $by?->id, 'decided_by_login' => $by?->github_login, 'decided_at' => now()]);
            $request->setRawAttributes($locked->getAttributes(), true);

            $apply($task);

            TaskLogger::info($task, 'Co-owner request resolved', ['co_owner_request_id' => $request->id, 'status' => $status->value, 'decided_by' => $by?->id]);

            return $task;
        };

        return $isTimeBounded
            ? ShortLockWait::transaction($resolve, fn (): Throwable => new HttpException(503, 'Yak is still handling another request for this task. Try again in a moment.'))
            : DB::transaction($resolve);
    }

    /**
     * Puts a failed approval back to Pending, but only while it is still the
     * approval this call made.
     *
     * @param  array{0: int|null, 1: string|null}  $previousResponsible
     */
    private function revertApproval(CoOwnerRequest $request, YakTask $task, User $approver, array $previousResponsible): void
    {
        DB::transaction(function () use ($request, $task, $approver, $previousResponsible): void {
            $reverted = CoOwnerRequest::whereKey($request->id)
                ->where('status', CoOwnerRequestStatus::Approved)
                ->where('decided_by_user_id', $approver->id)
                ->update(['status' => CoOwnerRequestStatus::Pending, 'decided_by_user_id' => null, 'decided_by_login' => null, 'decided_at' => null]);

            if ($reverted > 0) {
                YakTask::whereKey($task->id)->update(['responsible_user_id' => $previousResponsible[0], 'responsible_name' => $previousResponsible[1]]);
            }
        });
    }

    private function deleteBranch(CoOwnerRequest $request, YakTask $task): void
    {
        $branch = $request->judgedBranch();

        // The branch of a person existed before the thread and stays.
        if ($branch === null || ($request->thread_repository_id === null && $task->buildsOnExistingBranch())) {
            return;
        }

        try {
            $this->github->deleteBranch((int) config('yak.channels.github.installation_id'), $this->repositoryFor($request)->github_full_name, $branch);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Could not delete the branch of a resolved co-owner request', ['task_id' => $task->id, 'error' => $exception->getMessage()]);
        }
    }

    private function repositoryFor(CoOwnerRequest $request): Repository
    {
        return Repository::findOrFail($request->repository_id);
    }

    private function requireWriteAccess(Repository $repository, User $user, bool $isTimeBounded = false): void
    {
        match ($this->writeAccess->check($repository, $user, $isTimeBounded)) {
            'write' => null,
            'unlinked' => throw CoOwnerDecisionException::notLinked(),
            'error' => throw CoOwnerDecisionException::accessCheckFailed(),
            default => throw CoOwnerDecisionException::noWriteAccess($repository->github_full_name),
        };
    }

    private function announce(CoOwnerRequest $request): void
    {
        try {
            SendCoOwnerMessagesJob::dispatch($request->fresh() ?? $request, 'resolved')->afterCommit();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
