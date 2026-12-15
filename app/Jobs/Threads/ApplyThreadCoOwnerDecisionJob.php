<?php

namespace App\Jobs\Threads;

use App\Enums\CoOwnerRequestStatus;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Settings\GitHubAccountController;
use App\Http\Resources\CoOwnerPanelData;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerDecisionException;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\ThreadTasks;

/**
 * Applies Approve, Request changes, Reject or Withdraw from the thread page. Approve checks the person's write access
 * on GitHub again here, so a stale cached answer never lets the wrong person approve. A refusal ends the run as failed
 * with the reason; a failed approval has been put back to pending, and a GitHub outage keeps it.
 */
class ApplyThreadCoOwnerDecisionJob extends ThreadActionJob
{
    public const APPROVE = 'approve';

    public const REQUEST_CHANGES = 'request-changes';

    public const REJECT = 'reject';

    public const WITHDRAW = 'withdraw';

    public function __construct(int $actionRunId, public readonly ?int $threadId, public readonly int $userId, public readonly string $action, public readonly ?string $feedback = null, public readonly ?int $taskId = null)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not apply your decision. Nothing changed. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $user = User::query()->findOrFail($this->userId);
        $request = $this->coOwnerRequest() ?? throw new ThreadActionRefused('nothing_to_decide', 'This thread has nothing to decide.', [], 404);
        $decisions = app(CoOwnerDecisions::class);

        try {
            $result = match ($this->action) {
                self::APPROVE => $this->approve($run, $decisions, $request, $user),
                self::REQUEST_CHANGES => $this->requestChanges($run, $decisions, $request, $user),
                self::REJECT => $this->reject($run, $decisions, $request, $user),
                default => $this->withdraw($run, $decisions, $request, $user),
            };
        } catch (CoOwnerDecisionException $exception) {
            // A repeat by the person who already made this decision is a success for them, as it was on the app's routes.
            if ($exception->reason === CoOwnerDecisionException::ALREADY_RESOLVED && $this->isDecidedBy($request, $user)) {
                $run->succeed(['sentence' => 'Already done.']);

                return;
            }

            $run->forceFill(['result' => ['reason' => $exception->reason, 'keepsApproval' => $exception->reason === CoOwnerDecisionException::GITHUB_UNREACHABLE, 'status' => $exception->status] + ($exception->reason === CoOwnerDecisionException::NOT_LINKED ? ['connectUrl' => GitHubAccountController::connectUrl()] : [])])->save();
            $run->fail($this->describe($exception, $request));

            return;
        }

        $run->succeed($result);
    }

    /**
     * @return array{sentence: string}
     */
    private function approve(ActionRun $run, CoOwnerDecisions $decisions, CoOwnerRequest $request, User $user): array
    {
        $run->heartbeat('Checking your access on GitHub, then opening the pull request');
        app(GitHubWriteAccess::class)->forget($request->repository, $user);
        $approved = $decisions->approve($request, $user, keepsApprovalOnOutage: true);

        return ['sentence' => "Approved. PR #{$approved->pullRequestNumber()} is open."];
    }

    /**
     * @return array{sentence: string}
     */
    private function requestChanges(ActionRun $run, CoOwnerDecisions $decisions, CoOwnerRequest $request, User $user): array
    {
        $run->heartbeat('Checking your access on GitHub');
        $decisions->requestChanges($request, $user, (string) $this->feedback);

        return ['sentence' => 'Feedback sent. Yak is running a follow-up.'];
    }

    /**
     * @return array{sentence: string}
     */
    private function reject(ActionRun $run, CoOwnerDecisions $decisions, CoOwnerRequest $request, User $user): array
    {
        $run->heartbeat('Rejecting and deleting the branch');
        $decisions->reject($request, $user);

        return ['sentence' => 'Rejected. The branch was deleted.'];
    }

    /**
     * @return array{sentence: string}
     */
    private function withdraw(ActionRun $run, CoOwnerDecisions $decisions, CoOwnerRequest $request, User $user): array
    {
        $run->heartbeat('Withdrawing and deleting the branch');
        $decisions->withdraw($request, $user);

        return ['sentence' => 'Withdrawn. The branch was deleted.'];
    }

    private function coOwnerRequest(): ?CoOwnerRequest
    {
        if ($this->taskId !== null) {
            return CoOwnerPanelData::latestRequest(YakTask::query()->withoutGlobalScopes()->findOrFail($this->taskId));
        }

        return ThreadTasks::coOwnerRequest(Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId));
    }

    private function isDecidedBy(CoOwnerRequest $request, User $user): bool
    {
        $target = match ($this->action) {
            self::APPROVE => CoOwnerRequestStatus::Approved,
            self::REQUEST_CHANGES => CoOwnerRequestStatus::ChangesRequested,
            self::REJECT => CoOwnerRequestStatus::Rejected,
            default => CoOwnerRequestStatus::Withdrawn,
        };

        return CoOwnerRequest::query()->whereKey($request->id)->where('status', $target)->where('decided_by_user_id', $user->id)->exists();
    }

    private function describe(CoOwnerDecisionException $exception, CoOwnerRequest $request): string
    {
        if ($exception->reason !== CoOwnerDecisionException::GITHUB_FAILED) {
            return $exception->getMessage();
        }

        $repository = $request->repository->github_full_name;

        return $exception->status === null
            ? 'Yak could not open the pull request. The approval was withdrawn. Try again in a moment.'
            : "Approval withdrawn: GitHub answered {$exception->status} when Yak tried to open the pull request. If you no longer have write access to {$repository}, ask a repository admin.";
    }
}
