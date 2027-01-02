<?php

namespace App\Channels\GitHub;

use App\Actions\EnqueuePrReview;
use App\Actions\RecordPullRequestOutcome;
use App\Actions\Repositories\RenameRepositorySlug;
use App\Actions\StartSecondRound;
use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Enums\ThreadOwnerSide;
use App\Http\Concerns\RecordsWebhookTelemetry;
use App\Http\Concerns\VerifiesWebhookSignature;
use App\Http\Controllers\Controller;
use App\Jobs\AnswerReviewRequestJob;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\HandleCiJobFailureJob;
use App\Jobs\HandleIssueSummonJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\QuietPeriodReviewJob;
use App\Jobs\RecordCiJobGreenJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Jobs\Reviews\SyncPullRequestJob;
use App\Jobs\RunConfigCheckJob;
use App\Jobs\StartSecondRoundJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Jobs\SyncThreadCiChecksJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Jobs\TriageReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\BranchDeployment;
use App\Models\FollowUpPendingComment;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\Events\GitHubEventSource;
use App\Services\BranchDeploymentProvisioner;
use App\Services\CiFailure\CiFailureIntake;
use App\Services\DefaultBranchCi;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\Repositories\RepositoryVisibility;
use App\Services\RepositoryConfig;
use App\Services\RepositoryConfigCheck;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\TaskLogger;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\CiCheckDetails;
use App\Services\Threads\PullRequests\CommitChecks;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use App\Services\Threads\PullRequests\RoutedPullRequest;
use App\Services\Threads\PullRequests\ThreadPullRequestRouter;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadReviewFlow;
use App\Services\YakCommenterAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    use RecordsWebhookTelemetry;
    use VerifiesWebhookSignature;

    /** Events whose payload describes a state that a newer event can have replaced. */
    private const array EVENTS_THAT_AGE = ['pull_request', 'pull_request_review', 'push', 'delete'];

    /**
     * When a held pass is looked at again. The first wait is longer than GitHub's list of workflow runs lags behind its
     * events; the others are for a GitHub that does not answer.
     */
    private const array LOOK_AGAIN_SECONDS = [60, 300, 900, 1800, 3600];

    public function __invoke(Request $request, AppService $github): JsonResponse
    {
        $this->verifyWebhookSignature(
            $request,
            (string) config('yak.channels.github.webhook_secret'),
            'X-Hub-Signature-256',
        );

        $event = (string) $request->header('X-GitHub-Event', '');
        $action = (string) $request->input('action', '');
        $guid = (string) $request->header('X-GitHub-Delivery', '');
        $resent = app(ResentDeliveries::class);
        $isResent = $resent->wasRequested($guid);

        $response = $this->recordWebhook(
            'github',
            $action !== '' ? "{$event}.{$action}" : $event,
            fn (): JsonResponse => match (true) {
                $this->isFromUnknownAccount($request) => response()->json(['ok' => true, 'skipped' => 'account not on Yak']),
                $isResent && in_array($event, self::EVENTS_THAT_AGE, true) => $this->queue($request, 'runLateEvent', [$event], $event === 'pull_request_review' ? $this->pullRequestLockKey($request) : null, isIdempotent: true),
                default => $this->route($request, $github, $event),
            },
            ['repo' => (string) $request->input('repository.full_name', '')],
        );

        if ($isResent) {
            $resent->settle($guid);
        }

        return $response;
    }

    /**
     * Whether the event comes from another account than the company's, about a repository that is not on Yak. Anyone on
     * GitHub can install a public app, and what they do there must cost Yak no job and no call.
     */
    private function isFromUnknownAccount(Request $request): bool
    {
        $installationId = (int) $request->input('installation.id');
        $companyInstallationId = (int) config('yak.channels.github.installation_id');

        return $installationId > 0 && $companyInstallationId > 0 && $installationId !== $companyInstallationId
            && $this->resolveRepositoryFromPayload($request) === null;
    }

    /**
     * Handles an event that GitHub sent again after Yak missed it. Newer events may have arrived first, so the facts in
     * the payload are replaced with what GitHub says now, and an event that no longer holds is dropped. GitHub is asked
     * before anything is recorded, so a retry after a failed lookup repeats no work.
     */
    public function runLateEvent(Request $request, string $event): JsonResponse
    {
        $github = app(AppService::class);
        $request->headers->set('X-GitHub-Event', $event);

        $repository = $this->resolveRepositoryFromPayload($request);

        if ($repository === null) {
            return $this->route($request, $github, $event);
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $fullName = $repository->github_full_name;

        if ($event === 'pull_request_review') {
            return $this->runLateReview($request, $github, $installationId, $fullName);
        }

        if ($event === 'pull_request') {
            $pullRequest = $github->getPullRequestOrFail($installationId, $fullName, (int) $request->input('pull_request.number'));

            if ($pullRequest === null || (($pullRequest['state'] ?? null) === 'closed') !== ($request->input('action') === 'closed')) {
                return response()->json(['ok' => true, 'skipped' => 'late event, the pull request has moved on']);
            }

            $request->merge(['pull_request' => $pullRequest]);
            $response = $this->isReviewedAtHead($pullRequest) && in_array($request->input('action'), ['opened', 'reopened', 'ready_for_review', 'synchronize'], true)
                ? $this->recordLatePullRequest($request, $pullRequest, $fullName)
                : $this->route($request, $github, $event);
            $this->recordPullRequestFacts(fn (PullRequestFacts $facts) => $facts->recordRequestedReviewers($pullRequest, $fullName));

            return $response;
        }

        $branch = match (true) {
            $event === 'push' && str_starts_with((string) $request->input('ref'), 'refs/heads/') => substr((string) $request->input('ref'), strlen('refs/heads/')),
            $event === 'delete' && $request->input('ref_type') === 'branch' => (string) $request->input('ref'),
            default => null,
        };

        if ($branch !== null) {
            $headSha = $github->findBranchHeadSha($installationId, $fullName, $branch);

            if (($headSha === null) !== ($event === 'delete')) {
                return response()->json(['ok' => true, 'skipped' => 'late event, the branch has moved on']);
            }

            if ($headSha !== null) {
                $request->merge(['after' => $headSha]);
            }
        }

        return $this->route($request, $github, $event);
    }

    /**
     * @param  array<string, mixed>  $pullRequest
     */
    private function isReviewedAtHead(array $pullRequest): bool
    {
        return PrReview::query()
            ->where('pr_url', (string) ($pullRequest['html_url'] ?? ''))
            ->where('commit_sha_reviewed', (string) data_get($pullRequest, 'head.sha', ''))
            ->whereNull('dismissed_at')
            ->exists();
    }

    /**
     * A late event on a pull request whose newest commit Yak already reviewed updates the facts and the preview only:
     * the normal handling would review the commit again, or withdraw an approval that is about this very commit.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    private function recordLatePullRequest(Request $request, array $pullRequest, string $fullName): JsonResponse
    {
        $action = (string) $request->input('action');

        $this->recordPullRequestActivity($request, 'pull_request');
        $this->recordPullRequestFacts(fn (PullRequestFacts $facts) => $facts->recordPullRequest($pullRequest, $fullName));

        if ($action === 'reopened') {
            app(ThreadPullRequestSync::class)->recordReopened((string) $request->input('pull_request.html_url', ''));
        }

        $this->maybeDispatchConfigCheck($request, $action);
        $this->maybeDispatchDeployment($request, $action);

        return response()->json(['ok' => true, 'skipped' => 'late event, this commit is already reviewed']);
    }

    /** Runs a late review, then records the reviewer's verdicts in GitHub's order, so the newest one stands. */
    private function runLateReview(Request $request, AppService $github, int $installationId, string $fullName): JsonResponse
    {
        $number = (int) $request->input('pull_request.number');
        $login = (string) $request->input('review.user.login', '');
        $reviews = array_filter(
            $github->listPullRequestReviews($installationId, $fullName, $number),
            fn (array $review): bool => strcasecmp((string) data_get($review, 'user.login', ''), $login) === 0,
        );

        $this->recordPullRequestActivity($request, 'pull_request_review');
        $this->queueReviewThreadSync($request, 'pull_request_review');
        $response = $this->runFeedback($request, 'pull_request_review');

        $this->recordPullRequestFacts(function (PullRequestFacts $facts) use ($reviews, $fullName, $number): void {
            foreach ($reviews as $review) {
                $facts->recordReview($review, 'submitted', $fullName, $number);
            }
        });

        return $response;
    }

    private function route(Request $request, AppService $github, string $event): JsonResponse
    {
        $this->recordPullRequestActivity($request, $event);
        $this->queueReviewThreadSync($request, $event);

        if ($event === 'check_suite') {
            return $this->handleCheckSuite($request, $github);
        }

        if ($event === 'check_run') {
            return $request->input('action') === 'rerequested' && $request->input('check_run.name') === RepositoryConfigCheck::CHECK_NAME
                ? $this->rerunConfigCheck($request, 'check_run')
                : response()->json(['ok' => true, 'skipped' => 'not a re-run of the config check']);
        }

        if ($event === 'workflow_job') {
            return $this->handleWorkflowJob($request);
        }

        if ($event === 'push') {
            return $this->handlePush($request);
        }

        if ($event === 'delete') {
            return $this->handleDeploymentDelete($request);
        }

        if ($event === 'issue_comment') {
            if ($request->input('action') === 'created' && isset(((array) $request->input('issue', []))['pull_request'])) {
                return $this->queue($request, 'runFeedback', [$event], $this->pullRequestLockKey($request, 'issue.number'));
            }

            return $this->handleIssueComment($request, $github);
        }

        if ($event === 'issues') {
            return $request->input('action') === 'opened'
                ? $this->dispatchIssueSummon($request, (array) $request->input('issue', []), commentId: null)
                : response()->json(['ok' => true, 'skipped' => 'not a new issue']);
        }

        if ($event === 'pull_request_review_comment') {
            if ((bool) config('yak.followup.github_review_triage_enabled', true)) {
                return response()->json(['ok' => true, 'skipped' => 'handled by review triage']);
            }

            if ($request->input('action') === 'created') {
                return $this->queue($request, 'runFeedback', [$event], $this->pullRequestLockKey($request));
            }

            return $this->handlePullRequestReviewComment($request, $github);
        }

        if ($event === 'pull_request_review_thread') {
            if ($request->input('action') === 'resolved') {
                return $this->queue($request, 'runFeedback', [$event], $this->pullRequestLockKey($request));
            }

            return $this->handleReviewThread($request, $github);
        }

        if ($event === 'pull_request_review') {
            if (in_array($request->input('action'), ['submitted', 'dismissed'], true)) {
                return $this->queue($request, 'runFeedback', [$event], $this->pullRequestLockKey($request));
            }

            return $this->handlePullRequestReview($request, $github);
        }

        if ($event === 'repository') {
            return $this->handleRepositoryEvent($request);
        }

        if ($event !== 'pull_request') {
            return response()->json(['ok' => true, 'skipped' => "unhandled event: {$event}"]);
        }

        $action = $request->input('action');

        if (in_array($action, ['opened', 'reopened', 'ready_for_review', 'converted_to_draft', 'synchronize', 'edited', 'closed'], true)) {
            $this->recordPullRequestFacts(fn (PullRequestFacts $facts) => $facts->recordPullRequest(
                (array) $request->input('pull_request'),
                (string) $request->input('repository.full_name'),
            ));
        }

        if (in_array($action, ['opened', 'reopened', 'synchronize'], true) || ($action === 'edited' && $request->has('changes.base'))) {
            $this->recordPullRequestFacts(fn () => RefreshPullRequestMergeabilityJob::dispatch(
                (string) $request->input('repository.full_name'),
                (int) $request->input('pull_request.number'),
            ));
        }

        if ($action === 'reopened') {
            app(ThreadPullRequestSync::class)->recordReopened((string) $request->input('pull_request.html_url', ''));
        }

        if (in_array($action, ['closed', 'opened', 'ready_for_review', 'reopened', 'synchronize'], true)) {
            $this->updateReviewCopies($request, $action);
        }

        if ($action === 'closed') {
            app(CiFailureIntake::class)->resolveClosedPullRequest($request);
            $this->maybeDispatchDeployment($request, 'closed');

            return $this->handleClosed($request);
        }

        $this->maybeDispatchConfigCheck($request, (string) $action);

        if ($action === 'synchronize') {
            // Pushes still refresh the branch deployment, but no longer
            // auto-trigger a re-review — the author asks for one via
            // GitHub's "Re-request review" button when they're ready.
            $this->maybeDispatchDeployment($request, $action);
            $this->maybeDispatchDescriptionSync($request);

            $repository = $this->resolveRepositoryFromPayload($request);

            if ($repository !== null) {
                if ($repository->is_active && $repository->approvalLevel() >= 2 && ! ThreadReviewFlow::holds((string) $request->input('pull_request.html_url', ''))) {
                    QuietPeriodReviewJob::dispatch(
                        $repository->id,
                        (int) $request->input('pull_request.number'),
                        (string) $request->input('pull_request.head.sha'),
                    )->delay(now()->addMinutes(60));
                }

                WithdrawApprovalsOnPushJob::dispatch($repository->id, (array) $request->input('pull_request'));
            }

            return response()->json(['ok' => true, 'skipped' => 'synchronize does not trigger review']);
        }

        if ($action === 'edited' && $request->has('changes.base')) {
            // A new base branch changes the diff without moving the head.
            $repository = $this->resolveRepositoryFromPayload($request);

            if ($repository !== null) {
                WithdrawApprovalsOnPushJob::dispatch($repository->id, (array) $request->input('pull_request'));
            }

            return response()->json(['ok' => true, 'skipped' => 'edit did not change the base branch approval']);
        }

        if (in_array($action, ['opened', 'ready_for_review', 'reopened'], true)) {
            $this->maybeDispatchDeployment($request, $action);

            return $this->queue($request, 'runReviewTrigger', [$action], $this->pullRequestLockKey($request));
        }

        if ($action === 'review_requested') {
            return $this->queue($request, 'runReviewTrigger', ['review_requested'], $this->pullRequestLockKey($request));
        }

        return response()->json(['ok' => true, 'skipped' => "unhandled action: {$action}"]);
    }

    /**
     * A review, a review comment, a review thread or a comment on a pull request a thread holds queues a fetch of what
     * people said there. The fetch calls GitHub, so only the queued job makes it. Yak's own events
     * and pull requests of context repos are left out, and the other handlers run as before.
     */
    private function queueReviewThreadSync(Request $request, string $event): void
    {
        $isComment = $event === 'issue_comment' && isset(((array) $request->input('issue', []))['pull_request']);

        if (! $isComment && ! in_array($event, ['pull_request_review', 'pull_request_review_comment', 'pull_request_review_thread'], true)) {
            return;
        }

        $repoFullName = (string) $request->input('repository.full_name');
        $number = (int) $request->input($isComment ? 'issue.number' : 'pull_request.number');

        try {
            $sender = strtolower((string) $request->input('sender.login', ''));
            $botLogin = strtolower(app(AppService::class)->knownAppBotLogin());
            $isYak = $sender !== '' && ($sender === $botLogin || $sender . '[bot]' === $botLogin);

            if ($number > 0 && $repoFullName !== '' && ! $isYak && app(PullRequestFacts::class)->rowsFor($repoFullName, $number)->contains(fn (ThreadRepository $row): bool => $row->isChangesRepo())) {
                SyncPullRequestReviewThreadsJob::dispatch($repoFullName, $number);
            }
        } catch (\Throwable $exception) {
            Log::warning('Queueing the review thread sync failed', ['error' => $exception->getMessage(), 'repository' => $repoFullName, 'pullRequestNumber' => $number]);
        }
    }

    /**
     * Notes what a delivery changes for the viewer's thread state: the reviewers asked, the thread's latest pull
     * request event, and a fresh read of the pull request's mergeability after a check or review result.
     */
    private function recordPullRequestActivity(Request $request, string $event): void
    {
        // Whether a new issue is for Yak itself or for an automation can take a question to GitHub.
        if ($event === 'issues' && app(GitHubEventSource::class)->mustAskGitHub($request)) {
            $this->dispatchJob($request, 'runAutomationEvent', [$event]);
        } else {
            app(GitHubEventSource::class)->fromWebhook($request, $event);
        }

        $this->recordPullRequestFacts(fn () => $this->queuePullRequestSync($request, $event));
        $this->recordPullRequestFacts(function (PullRequestFacts $facts) use ($request, $event): void {
            $action = (string) $request->input('action');
            $repoFullName = (string) $request->input('repository.full_name');
            $appId = (string) config('yak.channels.github.app_id');

            if ($event === 'pull_request') {
                $number = (int) $request->input('pull_request.number');

                if (in_array($action, ['opened', 'synchronize', 'reopened', 'ready_for_review'], true)) {
                    $facts->recordRequestedReviewers((array) $request->input('pull_request'), $repoFullName);
                }

                if (in_array($action, ['review_requested', 'review_request_removed'], true)) {
                    $isPersonAsked = $action === 'review_requested' && $request->input('requested_reviewer.type') !== 'Bot';
                    $facts->recordReviewRequest($repoFullName, $number, (string) $request->input('requested_reviewer.login', ''), $isPersonAsked);
                }

                if ($action === 'closed') {
                    app(ArmedMerges::class)->pullRequestWithoutThreadEnded($repoFullName, $number, (bool) $request->input('pull_request.merged'));
                }

                $rows = $facts->rowsFor($repoFullName, $number);
                $facts->touchThreads($rows);
                app(ArmedMerges::class)->nudge($rows);

                return;
            }

            $numbers = match ($event) {
                'pull_request_review', 'pull_request_review_comment' => [(int) $request->input('pull_request.number')],
                'issue_comment' => isset(((array) $request->input('issue', []))['pull_request']) ? [(int) $request->input('issue.number')] : [],
                'check_suite', 'check_run' => array_map(fn (mixed $pullRequest): int => (int) data_get($pullRequest, 'number', 0), (array) $request->input("{$event}.pull_requests", [])),
                default => [],
            };
            $headSha = match ($event) {
                'check_suite', 'check_run' => (string) $request->input("{$event}.head_sha", ''),
                'status' => (string) $request->input('sha', ''),
                default => null,
            };
            $isYakCheck = $appId !== '' && (string) $request->input("{$event}.app.id", '') === $appId;
            $isResult = match ($event) {
                'check_suite', 'check_run' => $action === 'completed' && ! $isYakCheck,
                'status' => true,
                'pull_request_review' => in_array($action, ['submitted', 'dismissed'], true),
                default => false,
            };

            if (! in_array($event, ['pull_request_review', 'pull_request_review_comment', 'issue_comment', 'check_suite', 'check_run', 'status'], true) || $isYakCheck) {
                return;
            }

            $rows = $facts->rowsForEvent($repoFullName, array_values(array_filter($numbers)), $headSha)->filter(fn (ThreadRepository $row): bool => $row->isChangesRepo());
            $facts->touchThreads($rows);
            app(ArmedMerges::class)->nudge($rows);

            if ($isResult) {
                foreach ($rows->pluck('pull_request_number')->filter()->unique() as $number) {
                    RefreshPullRequestMergeabilityJob::dispatch($repoFullName, (int) $number);
                }
            }
        });
    }

    /**
     * Queues a fresh read of each pull request that a delivery changes, for the list of open pull requests. Pull
     * requests from forks are not supported.
     */
    private function queuePullRequestSync(Request $request, string $event): void
    {
        if (! in_array($event, ['pull_request', 'pull_request_review', 'check_suite', 'check_run', 'status'], true)
            || (in_array($event, ['check_suite', 'check_run'], true) && $request->input('action') !== 'completed')) {
            return;
        }

        $head = $request->input('pull_request.head.repo.full_name');

        if (is_string($head) && strcasecmp($head, (string) $request->input('repository.full_name')) !== 0) {
            return;
        }

        $repository = $this->resolveRepositoryFromPayload($request);

        // A deactivated repository stays in the list, so its pull requests are kept fresh too.
        if ($repository === null) {
            return;
        }

        $numbers = match ($event) {
            'pull_request', 'pull_request_review' => [(int) $request->input('pull_request.number')],
            default => PullRequest::query()->open()->where('repo', $repository->slug)
                ->where('head_sha', (string) $request->input($event === 'status' ? 'sha' : "{$event}.head_sha"))
                ->pluck('number')->all(),
        };

        foreach (array_filter($numbers) as $number) {
            SyncPullRequestJob::dispatch($repository->id, (int) $number)->delay(now()->addSeconds(5));
        }
    }

    /**
     * Queues the part of a delivery that calls GitHub. The job runs the decision together with the lookup it depends on
     * and records the delivery's telemetry outcome.
     *
     * @param  list<mixed>  $arguments
     */
    private function queue(Request $request, string $method, array $arguments = [], ?string $lockKey = null, bool $isIdempotent = false): JsonResponse
    {
        $this->dispatchJob($request, $method, $arguments, $lockKey, withTelemetry: true, isIdempotent: $isIdempotent);

        return response()->json(['ok' => true, 'queued' => true]);
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function dispatchJob(Request $request, string $method, array $arguments = [], ?string $lockKey = null, bool $withTelemetry = false, bool $isIdempotent = false, ?int $delaySeconds = null): void
    {
        $event = (string) $request->header('X-GitHub-Event', '');
        $action = (string) $request->input('action', '');

        ProcessWebhookJob::dispatch(
            self::class,
            $method,
            $request->all(),
            $arguments,
            $lockKey,
            $withTelemetry ? [
                'channel' => 'github',
                'event' => $action !== '' ? "{$event}.{$action}" : $event,
                'properties' => ['repo' => (string) $request->input('repository.full_name', '')],
            ] : null,
            $isIdempotent,
        )->delay($delaySeconds);
    }

    private function pullRequestLockKey(Request $request, string $numberKey = 'pull_request.number'): string
    {
        return 'github-pr:' . $request->input('repository.full_name', '') . ':' . $request->input($numberKey, '');
    }

    /** Starts the automations of an event whose sender GitHub has to be asked about. Runs in a queued job. */
    public function runAutomationEvent(Request $request, string $event): JsonResponse
    {
        app(GitHubEventSource::class)->fromWebhook($request, $event);

        return response()->json(['ok' => true]);
    }

    /** Runs a comment, review or review thread event whose author checks and replies call GitHub. */
    public function runFeedback(Request $request, string $event): JsonResponse
    {
        $github = app(AppService::class);

        if ($event === 'pull_request_review') {
            $this->recordPullRequestFacts(fn (PullRequestFacts $facts) => $facts->recordReview(
                (array) $request->input('review'),
                (string) $request->input('action'),
                (string) $request->input('repository.full_name'),
                (int) $request->input('pull_request.number'),
            ));

            return $this->handlePullRequestReview($request, $github);
        }

        return match ($event) {
            'issue_comment' => $this->handleIssueComment($request, $github),
            'pull_request_review_comment' => $this->handlePullRequestReviewComment($request, $github),
            default => $this->handleReviewThread($request, $github),
        };
    }

    /** Runs the review trigger of an opened, reopened, ready or review-requested pull request. */
    public function runReviewTrigger(Request $request, string $action): JsonResponse
    {
        if ($action === 'review_requested') {
            $requestedLogin = (string) $request->input('requested_reviewer.login', '');

            if ($requestedLogin === '' || $requestedLogin !== app(AppService::class)->appBotLogin()) {
                return response()->json(['ok' => true, 'skipped' => 'review requested from someone other than yak']);
            }
        }

        return $this->handleReviewTrigger($request, $action);
    }

    /** Reads the visibility of a repository from GitHub after a rename, transfer or privatization. */
    public function refreshVisibility(Request $request, bool $onlyWhenUnknown): JsonResponse
    {
        $repository = $this->resolveRepositoryFromPayload($request);

        if ($repository === null) {
            return response()->json(['ok' => true, 'skipped' => 'repo not registered']);
        }

        $visibility = app(RepositoryVisibility::class);
        $onlyWhenUnknown ? $visibility->ensureKnown($repository->refresh()) : $visibility->refresh($repository);

        return response()->json(['ok' => true, 'updated' => true]);
    }

    /**
     * Stores PR facts for the review queue; a storage failure never blocks the real handlers.
     *
     * @param  callable(PullRequestFacts): mixed  $record
     */
    private function recordPullRequestFacts(callable $record): void
    {
        try {
            $record(app(PullRequestFacts::class));
        } catch (\Throwable $exception) {
            Log::warning('Recording pull request facts failed', [
                'error' => $exception->getMessage(),
                'repository' => (string) request()->input('repository.full_name'),
                'pullRequestNumber' => (int) request()->input('pull_request.number'),
            ]);
        }
    }

    private function handleWorkflowJob(Request $request): JsonResponse
    {
        $this->syncThreadCiChecks($request);

        $intake = app(CiFailureIntake::class);
        $repository = $intake->accepts($request);

        if ($repository === null) {
            return response()->json(['ok' => true, 'skipped' => 'workflow_job not counted']);
        }

        if ($request->input('workflow_job.conclusion') === 'success') {
            if (! $intake->greenMatters($repository, $request)) {
                return response()->json(['ok' => true, 'skipped' => 'green job changes nothing']);
            }

            RecordCiJobGreenJob::dispatch($repository->id, $request->input());

            return response()->json(['ok' => true, 'dispatched' => true]);
        }

        HandleCiJobFailureJob::dispatch($repository->id, $request->input());

        return response()->json(['ok' => true, 'dispatched' => true]);
    }

    /**
     * Queues a fresh read of the CI checks of every thread whose branch the workflow job ran on,
     * so an open thread page follows GitHub as jobs queue, start and finish.
     */
    private function syncThreadCiChecks(Request $request): void
    {
        $branch = (string) $request->input('workflow_job.head_branch', '');
        $repository = $branch === '' ? null : $this->resolveRepositoryFromPayload($request);

        if ($repository === null) {
            return;
        }

        YakTask::query()
            ->where('repo', $repository->slug)
            ->where('branch_name', $branch)
            ->whereNotNull('thread_id')
            ->distinct()
            ->pluck('thread_id')
            ->each(fn (mixed $threadId) => SyncThreadCiChecksJob::dispatch((int) $threadId));
    }

    private function handleCheckSuite(Request $request, AppService $github): JsonResponse
    {
        if ($request->input('action') === 'rerequested') {
            return $this->rerunConfigCheck($request, 'check_suite');
        }

        if ($request->input('action') !== 'completed') {
            return response()->json(['ok' => true, 'skipped' => 'not a check_suite.completed event']);
        }

        // Yak's own checks (the review check, the config check) are not CI results.
        $appId = (string) config('yak.channels.github.app_id');
        if ($appId !== '' && (string) $request->input('check_suite.app.id', '') === $appId) {
            return response()->json(['ok' => true, 'skipped' => 'check suite of Yak itself']);
        }

        /** @var string $branch */
        $branch = $request->input('check_suite.head_branch', '');

        $repository = $this->resolveRepositoryFromPayload($request);

        $routed = $this->routeThreadRepository(
            $request,
            $this->checkSuitePullRequestNumbers($request),
            $branch,
            (string) $request->input('check_suite.head_sha', ''),
            (string) $request->input('check_suite.head_repository.full_name', ''),
        );

        // A person's branch counts only when a thread continues it, or when its pull request belongs to an open thread. In
        // the second case the result goes to the repo row: the tasks that name such a branch are reviews and comments.
        $isLinked = $routed?->row->pull_request_url !== null && $routed->row->branch === $branch && $routed->thread->isOpen();

        if (! str_starts_with($branch, 'yak/') && ! $isLinked && ! $this->isContinuedBranch($repository, $branch)) {
            return response()->json(['ok' => true, 'skipped' => 'not a yak branch']);
        }

        return $this->queue($request, 'continueCheckSuite', [], $this->checkSuiteLockKey($request));
    }

    private function checkSuiteLockKey(Request $request): string
    {
        return 'github-check-suite:' . $request->input('repository.full_name', '') . ':' . $request->input('check_suite.head_branch', '');
    }

    /**
     * The part of a completed check suite that asks GitHub for the branch head, the failed output and the re-runs.
     *
     * @param  int  $looks  how often this pass was held before
     */
    public function continueCheckSuite(Request $request, int $looks = 0): JsonResponse
    {
        $github = app(AppService::class);

        /** @var string $branch */
        $branch = $request->input('check_suite.head_branch', '');

        $repository = $this->resolveRepositoryFromPayload($request);

        $routed = $this->routeThreadRepository(
            $request,
            $this->checkSuitePullRequestNumbers($request),
            $branch,
            (string) $request->input('check_suite.head_sha', ''),
            (string) $request->input('check_suite.head_repository.full_name', ''),
        );

        // GitHub names the commit of every check suite; one that does not cannot be about the pushed commit.
        $hasNoCommit = blank($request->input('check_suite.head_sha')) && $routed?->row?->last_pushed_sha !== null;

        if ($hasNoCommit || ! app(CommitChecks::class)->isAboutBranchHead($routed?->row, (string) $request->input('check_suite.head_sha', ''))) {
            return response()->json(['ok' => true, 'skipped' => 'the branch has another commit now']);
        }

        // A failure counts at once; a pass counts only when it is the last answer.
        if ($this->hasPassed($request) && $repository?->settings()->ciSystem() === 'github_actions') {
            // The workflow of an old pass can have run again since, so a later look reads its run like the others.
            $checkSuiteId = $looks > 0 ? null : (int) $request->input('check_suite.id');
            $others = app(CommitChecks::class)->otherWorkflows($repository, $branch, (string) $request->input('check_suite.head_sha', ''), $checkSuiteId);

            if (in_array($others, ['running', 'unknown'], true)) {
                // Workflows that start with the pull request run on a commit that passed before it opened.
                if ($routed?->row->ci_status === 'passing') {
                    $routed->row->reopenChecks();
                }

                // GitHub's list lags behind its events, so two workflows that end together can each hold the other's pass.
                // Without an answer no other event may come, and the CI timeout asks only about a row that waits.
                $delaySeconds = $looks === 0 || $others === 'unknown' ? self::LOOK_AGAIN_SECONDS[$looks] ?? null : null;

                if ($delaySeconds !== null) {
                    $this->dispatchJob($request, 'continueCheckSuite', [$looks + 1], $this->checkSuiteLockKey($request), delaySeconds: $delaySeconds);
                }

                return response()->json(['ok' => true, 'skipped' => 'other workflows of the commit still run']);
            }

            // A workflow that skipped its work says nothing against the failure of another one, and neither does an old pass.
            if ($others === 'failed' && ($looks > 0 || $request->input('check_suite.conclusion') !== 'success')) {
                return response()->json(['ok' => true, 'skipped' => 'another workflow of the commit failed']);
            }
        }

        // A thread's primary repo belongs to the task path only while a run waits on its CI. Later turns push
        // to the branch without a run, so their CI goes through the repo row like any other repo of the thread.
        if ($routed !== null && (! $routed->isPrimary || ($routed->thread->isOpen() && ! $this->codeRunsOn($repository, $branch)->whereIn('status', [TaskStatus::AwaitingCi, TaskStatus::Running, TaskStatus::Retrying])->exists()))) {
            return $this->handleThreadRepositoryCheckSuite($request, $github, $routed);
        }

        // Follow-ups push to their parent's branch. A newer run can start while
        // an older one waits on CI, and it has not pushed yet, so the result
        // belongs to the newest run waiting on CI; ProcessCIResultJob hands it
        // on to the newer run. With no run waiting, the newest run gets it.
        if ($repository === null) {
            return response()->json(['ok' => true, 'skipped' => 'repo not registered']);
        }

        if ($repository->settings()->ciSystem() !== 'github_actions') {
            return response()->json(['ok' => true, 'skipped' => 'wrong CI system']);
        }

        // A branch name proves nothing about whose commit ran: the commit must be the head of that branch on the
        // base repository. A result GitHub cannot confirm is dropped; yak:timeout-ci asks GitHub again later.
        $headSha = (string) $request->input('check_suite.head_sha', '');

        if ($headSha === '' || ($routed?->row?->last_pushed_sha !== $headSha && ! $this->isBranchHead($github, $repository, $branch, $headSha))) {
            return response()->json(['ok' => true, 'skipped' => 'commit is not the head of the branch on the repository']);
        }

        $codeRuns = $this->codeRunsOn($repository, $branch);
        $task = (clone $codeRuns)->whereIn('status', [TaskStatus::AwaitingCi, TaskStatus::Retrying])->latest('id')->first()
            ?? $codeRuns->latest('id')->first();

        if (! $task) {
            return response()->json(['ok' => true, 'skipped' => 'no task found for branch']);
        }

        // The run has pushed nothing yet, so the result is about a commit that a person pushed before.
        if ($task->status === TaskStatus::Running && $task->buildsOnExistingBranch()) {
            return response()->json(['ok' => true, 'skipped' => 'the run has not pushed yet']);
        }

        $passed = $this->hasPassed($request);

        $output = null;
        if (! $passed) {
            $installationId = (int) config('yak.channels.github.installation_id');
            $commitSha = (string) $request->input('check_suite.head_sha', '');

            if ($installationId > 0 && $commitSha !== '') {
                if ($this->rerunFailedWorkflowsOnce($github, $task, $installationId, $repository, $branch, $commitSha)) {
                    return response()->json(['ok' => true, 'skipped' => 'rerunning failed jobs']);
                }

                $output = $github->getFailedCheckRunOutput($installationId, $repository->github_full_name, $commitSha);
            }
        }

        if ($task->thread_id !== null) {
            ThreadRepository::query()
                ->where('thread_id', $task->thread_id)
                ->where('role', 'primary')
                ->update(['ci_checks' => json_encode(CiCheckDetails::collect($github, $repository->github_full_name, $headSha, $output))]);
        }

        ProcessCIResultJob::dispatch($task, $passed, $output, $headSha);

        return response()->json(['ok' => true, 'dispatched' => true]);
    }

    private function hasPassed(Request $request): bool
    {
        return in_array($request->input('check_suite.conclusion'), AppService::PASSING_CONCLUSIONS, true);
    }

    private function isBranchHead(AppService $github, Repository $repository, string $branch, string $headSha): bool
    {
        try {
            return $github->getBranchHeadSha((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $branch) === $headSha;
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * The thread repo row a PR event belongs to when it is not the primary
     * repo's: an extra changes repo or a context repo. Null sends the event
     * down the single-repo task path.
     *
     * @param  list<int>  $prNumbers
     */
    private function routeSiblingEvent(Request $request, array $prNumbers, ?string $branch = null, ?string $headSha = null, ?string $headRepositoryFullName = null): ?RoutedPullRequest
    {
        $routed = $this->routeThreadRepository($request, $prNumbers, $branch, $headSha, $headRepositoryFullName);

        return $routed?->isPrimary ? null : $routed;
    }

    /**
     * The thread repo row a PR event belongs to, primary or not.
     *
     * @param  list<int>  $prNumbers
     */
    private function routeThreadRepository(Request $request, array $prNumbers, ?string $branch = null, ?string $headSha = null, ?string $headRepositoryFullName = null): ?RoutedPullRequest
    {
        $repoFullName = (string) $request->input('repository.full_name', '');

        if ($repoFullName === '') {
            return null;
        }

        $router = app(ThreadPullRequestRouter::class);

        foreach ($prNumbers !== [] ? $prNumbers : [null] as $number) {
            $routed = $router->route($repoFullName, $number, $branch, $headSha, $headRepositoryFullName);

            if ($routed !== null) {
                return $routed;
            }
        }

        return null;
    }

    /**
     * A re-run of Yak's config check, by its own "Re-run" button (`check_run`) or "Re-run all checks"
     * (`check_suite`), runs it again on the same commit, for a change to the rules that Yak took up
     * after the check ran.
     *
     * @param  'check_run'|'check_suite'  $source
     */
    private function rerunConfigCheck(Request $request, string $source): JsonResponse
    {
        $appId = (string) config('yak.channels.github.app_id');
        $repository = $this->resolveRepositoryFromPayload($request);

        if ($appId === '' || (string) $request->input("{$source}.app.id", '') !== $appId || $repository === null || ! $repository->is_active) {
            return response()->json(['ok' => true, 'skipped' => 'not a check of Yak on an active repository']);
        }

        $pullRequestNumbers = array_values(array_filter(
            array_map(fn (mixed $pullRequest): int => (int) data_get($pullRequest, 'number', 0), (array) $request->input("{$source}.pull_requests", [])),
        ));

        foreach ($pullRequestNumbers as $pullRequestNumber) {
            RunConfigCheckJob::dispatch($repository->id, $pullRequestNumber, (string) $request->input("{$source}.head_sha"));
        }

        return response()->json(['ok' => true, 'config_checks' => count($pullRequestNumbers)]);
    }

    /**
     * @return list<int>
     */
    private function checkSuitePullRequestNumbers(Request $request): array
    {
        return array_values(array_filter(
            array_map(fn (mixed $pullRequest): int => (int) data_get($pullRequest, 'number', 0), (array) $request->input('check_suite.pull_requests', [])),
        ));
    }

    /** Whether a thread continues this branch, which a person made. Other branches without the `yak/` prefix are not Yak's to answer for. */
    private function isContinuedBranch(?Repository $repository, string $branch): bool
    {
        return $branch !== '' && $this->threadsContinuing($repository, $branch)->exists();
    }

    /**
     * @return Builder<Thread>
     */
    private function threadsContinuing(?Repository $repository, string $branch): Builder
    {
        return Thread::query()->withoutGlobalScopes()
            ->where('builds_on_existing_branch', true)
            ->where('repo', $repository?->slug)
            ->whereIn('id', YakTask::query()->withoutGlobalScopes()->whereNotNull('thread_id')->where('branch_name', $branch)->select('thread_id'))
            ->select('id');
    }

    /**
     * The code runs that a CI result of the branch can belong to. Reviews and `/yak` comments have a person's branch on
     * their tasks too, so on such a branch only the runs of the threads that continue it count.
     *
     * @return Builder<YakTask>
     */
    private function codeRunsOn(?Repository $repository, string $branch): Builder
    {
        return YakTask::query()
            ->where('branch_name', $branch)
            ->where('repo', $repository?->slug)
            ->where('answer_only', false)
            ->when(! str_starts_with($branch, 'yak/'), fn (Builder $query) => $query->whereIn('thread_id', $this->threadsContinuing($repository, $branch)));
    }

    private function handleThreadRepositoryCheckSuite(Request $request, AppService $github, RoutedPullRequest $routed): JsonResponse
    {
        if (! $routed->row->isChangesRepo()) {
            return response()->json(['ok' => true, 'skipped' => 'context repo']);
        }

        $repository = Repository::resolveFromGitHub(null, (string) $request->input('repository.full_name'));

        if (! $repository || $repository->settings()->ciSystem() !== 'github_actions') {
            return response()->json(['ok' => true, 'skipped' => 'wrong CI system']);
        }

        $passed = $this->hasPassed($request);
        $commitSha = (string) $request->input('check_suite.head_sha', '');
        $output = null;

        if (! $passed) {
            $installationId = (int) config('yak.channels.github.installation_id');

            if ($installationId > 0 && $commitSha !== '') {
                if ($routed->headTask !== null && $this->rerunFailedWorkflowsOnce($github, $routed->headTask, $installationId, $repository, (string) $request->input('check_suite.head_branch'), $commitSha, $routed->row)) {
                    return response()->json(['ok' => true, 'skipped' => 'rerunning failed jobs']);
                }

                $output = $github->getFailedCheckRunOutput($installationId, $repository->github_full_name, $commitSha);
            }
        }

        app(RepositoryCiRetry::class)->handleResult(
            $routed->row,
            $passed,
            $output,
            $commitSha !== '' ? $commitSha : null,
            CiCheckDetails::collect($github, $repository->github_full_name, $commitSha, $output),
            defersOptionalCheck: true,
        );

        return response()->json(['ok' => true, 'dispatched' => true]);
    }

    /**
     * A /yak comment or a review on a thread repo's PR starts a turn on the
     * thread that names the repo: an extra repo's PR, or a primary PR no Yak
     * task owns, such as one a person opened and the thread took up.
     *
     * @param  array<string, mixed>  $comment  the `comment` or `review` object
     */
    private function handleSiblingFeedback(Request $request, AppService $github, RoutedPullRequest $routed, array $comment, bool $isReview, bool $isReviewComment): JsonResponse
    {
        $row = $routed->row;

        if (! $row->isChangesRepo()) {
            return response()->json(['ok' => true, 'skipped' => 'context repo']);
        }

        /** @var array<string, mixed> $author */
        $author = (array) ($comment['user'] ?? []);

        if ($this->isBotAuthor($author, $github)) {
            return response()->json(['ok' => true, 'skipped' => 'yak authored comment']);
        }

        $login = (string) ($author['login'] ?? '');
        $body = (string) ($comment['body'] ?? '');
        $id = (int) ($comment['id'] ?? 0);

        if ($isReview) {
            $state = strtolower((string) ($comment['state'] ?? ''));
            $instructions = app(FollowUpCommentParser::class)->parse($body);

            if ($instructions === null) {
                return response()->json(['ok' => true, 'skipped' => 'no yak prefix']);
            }

            $prompt = RepositoryTurnPrompts::review($row, $state, $instructions, $login);
        } else {
            $instructions = app(FollowUpCommentParser::class)->parse($body);

            if ($instructions === null) {
                return response()->json(['ok' => true, 'skipped' => 'no yak prefix']);
            }

            $prompt = RepositoryTurnPrompts::comment(
                $row,
                $instructions,
                $login,
                $isReviewComment ? ($comment['path'] ?? null) : null,
                $isReviewComment ? ($comment['line'] ?? $comment['original_line'] ?? null) : null,
            );
        }

        $repoFullName = (string) $request->input('repository.full_name');

        if (! $this->mayStartYak($request, $author)) {
            return response()->json(['ok' => true, 'skipped' => 'commenter is not allowed to start yak']);
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId > 0 && $id > 0 && ! $isReview) {
            $github->addReaction($installationId, $repoFullName, $id, 'eyes', isReviewComment: $isReviewComment);
        }

        if (! $row->hasOpenPullRequest()) {
            if ($installationId > 0 && $row->pull_request_number !== null) {
                $github->commentOnPullRequest(
                    $installationId,
                    $repoFullName,
                    $row->pull_request_number,
                    "This PR is already merged or closed, so I can't push more changes here. Open a new issue or task and I'll pick it up.",
                );
            }

            return response()->json(['ok' => true, 'skipped' => 'pr not open']);
        }

        $prAuthorLogin = (string) ($request->input('issue.user.login') ?? $request->input('pull_request.user.login') ?? '');

        StartRepositoryTurnJob::dispatch($row->id, $prompt, $id ?: null, $login !== '' ? $login : null, $prAuthorLogin !== '' ? $prAuthorLogin : null, $instructions);

        return response()->json(['ok' => true, 'dispatched' => true]);
    }

    /**
     * Give each failed workflow run on a commit one re-run of its failed jobs
     * before the failure counts against the task.
     *
     * A flaky test otherwise costs a full agent retry, and when it flakes on
     * the last attempt the task fails outright. Only first attempts are
     * re-run, so a job that fails twice on the same commit reaches the agent.
     * The cache key absorbs duplicate check_suite events for the same run.
     * Returns true while a re-run is in flight, meaning the result is not
     * final yet.
     *
     * A commit whose every failure is on the default branch now gets no re-run.
     *
     * A branch behind a default branch that passes the failing checks gets no
     * re-run: it builds the branch's own files, so the caller updates the
     * branch first. The updated branch is current, so it gets the one re-run.
     */
    private function rerunFailedWorkflowsOnce(AppService $github, YakTask $task, int $installationId, Repository $repository, string $branch, string $commitSha, ?ThreadRepository $row = null): bool
    {
        $repoSlug = $repository->github_full_name;

        $failedFirstAttempts = array_filter(
            $github->listWorkflowRunsForCommit($installationId, $repoSlug, $commitSha),
            fn (array $run): bool => $run['status'] === 'completed'
                && in_array($run['conclusion'], ['failure', 'timed_out'], true)
                && (int) $run['run_attempt'] === 1,
        );

        if ($failedFirstAttempts !== [] && $this->updatesStaleBranchInstead($task, $row, $repository, $branch)) {
            return false;
        }

        // A failure the default branch has now would only fail again. The caller then waits for the default branch.
        if ($failedFirstAttempts !== [] && app(DefaultBranchCi::class)->failuresSharedWithDefaultBranch($repository, $commitSha) !== null) {
            TaskLogger::info($task, 'CI failed with failures the default branch has too, not repeating the jobs', ['commit' => $commitSha]);

            return false;
        }

        $isRerunPending = false;
        $rerunWorkflowNames = [];

        foreach ($failedFirstAttempts as $run) {
            $cacheKey = "yak:ci-rerun:{$run['id']}";

            if (! Cache::add($cacheKey, true, now()->addDay())) {
                $isRerunPending = true;

                continue;
            }

            if ($github->rerunFailedJobs($installationId, $repoSlug, (int) $run['id'])) {
                $rerunWorkflowNames[] = $run['name'];
            } else {
                Cache::forget($cacheKey);
            }
        }

        if ($rerunWorkflowNames === []) {
            return $isRerunPending;
        }

        TaskLogger::info($task, 'CI failed, re-running the failed jobs once to rule out a flaky test', [
            'workflows' => $rerunWorkflowNames,
            'commit' => $commitSha,
        ]);

        // yak:timeout-ci measures from updated_at, so the re-run gets a full window.
        $task->touch();

        return true;
    }

    /**
     * Whether the handling of this failure updates the branch from the default branch, so it needs no re-run.
     * A device-owned thread holds the failure instead. On the task path (no repo row), a run that still works
     * the branch, or takes it over, gets the failure as feedback, and a settled run ignores it.
     */
    private function updatesStaleBranchInstead(YakTask $task, ?ThreadRepository $row, Repository $repository, string $branch): bool
    {
        if ($task->thread?->owner_side === ThreadOwnerSide::Device) {
            return false;
        }

        if ($row === null && (! in_array($task->status, [TaskStatus::AwaitingCi, TaskStatus::Retrying], true) || $task->hasNewerCodeRun())) {
            return false;
        }

        return app(DefaultBranchCi::class)->isFailureFromStaleBase($repository, $branch, $row ?? $task);
    }

    private function handleClosed(Request $request): JsonResponse
    {
        /** @var string $prUrl */
        $prUrl = $request->input('pull_request.html_url', '');
        $merged = (bool) $request->input('pull_request.merged', false);

        $recorded = app(RecordPullRequestOutcome::class)->record(
            $prUrl,
            merged: $merged,
            mergedAt: $request->input('pull_request.merged_at'),
            closedAt: $request->input('pull_request.closed_at'),
            via: 'webhook',
            mergeCommitSha: $request->input('pull_request.merge_commit_sha'),
            mergedByLogin: $request->input('pull_request.merged_by.login'),
        );

        if (! $recorded) {
            return response()->json(['ok' => true, 'skipped' => 'no task found for PR']);
        }

        return response()->json(['ok' => true, 'updated' => true]);
    }

    /** A push changes the diff, so the description sections that depend on it are recomputed for Yak's own pull requests. */
    private function maybeDispatchDescriptionSync(Request $request): void
    {
        try {
            $repository = $this->resolveRepositoryFromPayload($request);
            $prNumber = (int) $request->input('pull_request.number');

            if ($repository !== null && OwnedPullRequest::find($repository->slug, $prNumber) !== null) {
                SyncPullRequestDescriptionJob::dispatch($repository->slug, $prNumber);
            }
        } catch (\Throwable $exception) {
            Log::warning('Dispatching the description sync failed', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * A pull request that is ready for review gets its build. New commits get new cases and a notice in the copies of the
     * reviewers. The end of a pull request removes all of it.
     */
    private function updateReviewCopies(Request $request, string $action): void
    {
        $repository = $this->resolveRepositoryFromPayload($request);
        $number = (int) $request->input('pull_request.number');

        if ($repository === null || $number === 0) {
            return;
        }

        if ($action === 'closed') {
            app(ReviewCopies::class)->removeForPullRequest($repository, $number);
            app(ReviewBuilds::class)->removeForPullRequest($repository, $number);

            return;
        }

        $headSha = (string) $request->input('pull_request.head.sha');

        if (! $request->boolean('pull_request.draft')) {
            app(ReviewBuilds::class)->requestAhead($repository, $number, $headSha, isPush: $action === 'synchronize');
        }

        if ($action !== 'synchronize') {
            return;
        }

        app(ReviewCopies::class)->recordNewCommits($repository, $number, $headSha);
        app(ReviewCasePicking::class)->request($repository, $number, pushedSha: $headSha);
    }

    private function maybeDispatchConfigCheck(Request $request, string $action): void
    {
        if (! in_array($action, ['opened', 'reopened', 'ready_for_review', 'synchronize'], true)) {
            return;
        }

        $repo = $this->resolveRepositoryFromPayload($request);

        if ($repo !== null && $repo->is_active && ! $repo->opensFromFork((array) $request->input('pull_request', []))) {
            RunConfigCheckJob::dispatch(
                $repo->id,
                (int) $request->input('pull_request.number'),
                (string) $request->input('pull_request.head.sha'),
            );
        }
    }

    private function maybeDispatchDeployment(Request $request, string $action): void
    {
        $repo = $this->resolveRepositoryFromPayload($request);

        if ($repo === null || ! $repo->deployments_enabled || $repo->opensFromFork((array) $request->input('pull_request', []))) {
            return;
        }

        if (in_array($action, ['opened', 'reopened'], true)) {
            if ((int) ($repo->current_template_version ?? 0) < 1) {
                // Repo hasn't been set up under the versioned-template regime yet.
                // Log and skip; operator needs to re-run SetupYakJob.
                Log::warning('Skipping deployment: repo has no versioned template', [
                    'repository_id' => $repo->id,
                    'repository_slug' => $repo->slug,
                    'branch' => $request->input('pull_request.head.ref'),
                ]);

                return;
            }

            $branch = (string) $request->input('pull_request.head.ref');
            $sha = (string) $request->input('pull_request.head.sha');
            $prNumber = (int) $request->input('pull_request.number');

            $deployment = app(BranchDeploymentProvisioner::class)->provision(
                $repo,
                $branch,
                $prNumber,
                headSha: $sha,
            );
            $deployment->update([
                'pr_number' => $prNumber,
                'pr_state' => 'open',
                'current_commit_sha' => $sha,
                'pushed_commit_sha' => null,
            ]);
            DeployBranchJob::dispatch($deployment->id);

            return;
        }

        if ($action === 'synchronize') {
            $branch = (string) $request->input('pull_request.head.ref');
            $sha = (string) $request->input('pull_request.head.sha');

            $deployment = BranchDeployment::where('repository_id', $repo->id)
                ->where('branch_name', $branch)
                ->whereNotIn('status', ['destroying', 'destroyed'])
                ->first();

            if ($deployment !== null) {
                UpdateDeploymentJob::dispatch($deployment->id, $sha);
            }

            return;
        }

        if ($action === 'closed') {
            $branch = (string) $request->input('pull_request.head.ref');
            $merged = (bool) $request->input('pull_request.merged', false);

            $deployment = BranchDeployment::where('repository_id', $repo->id)
                ->where('branch_name', $branch)
                ->first();

            if ($deployment !== null) {
                // pr_state is recorded even mid-teardown, so a redeploy queued
                // by an earlier reopen sees that the PR is closed again.
                $deployment->update(['pr_state' => $merged ? 'merged' : 'closed']);

                if (! in_array($deployment->status, [DeploymentStatus::Destroying, DeploymentStatus::Destroyed], true)) {
                    DestroyDeploymentJob::dispatch($deployment->id);
                }
            }
        }
    }

    private function handlePush(Request $request): JsonResponse
    {
        $repo = $this->resolveRepositoryFromPayload($request);

        $isDefaultBranch = $repo !== null && $request->input('ref') === 'refs/heads/' . $repo->default_branch;

        if ($isDefaultBranch) {
            app(RepositoryConfig::class)->forget($repo);
        }

        // A push can give every pull request that is based on the branch conflicts.
        if ($repo !== null && str_starts_with((string) $request->input('ref'), 'refs/heads/')) {
            $this->recordPullRequestFacts(function () use ($repo, $request, $isDefaultBranch): void {
                ThreadRepository::query()
                    ->where('repo', $repo->slug)
                    ->when(! $isDefaultBranch, fn ($query) => $query->where('pull_request_base_branch', substr((string) $request->input('ref'), strlen('refs/heads/'))))
                    ->where('pull_request_state', 'open')
                    ->whereNotNull('pull_request_number')
                    ->distinct()
                    ->pluck('pull_request_number')
                    ->each(fn ($number) => RefreshPullRequestMergeabilityJob::dispatch((string) $request->input('repository.full_name'), (int) $number));
            });
        }

        if ($repo === null || ! $repo->deployments_enabled) {
            return response()->json(['ok' => true, 'skipped' => 'deployments disabled or repo not found']);
        }

        $ref = (string) $request->input('ref', '');

        if (! str_starts_with($ref, 'refs/heads/')) {
            return response()->json(['ok' => true, 'skipped' => 'not a branch push']);
        }

        $branch = substr($ref, strlen('refs/heads/'));
        $sha = (string) $request->input('after');

        $deployment = BranchDeployment::where('repository_id', $repo->id)
            ->where('branch_name', $branch)
            ->whereNotIn('status', ['destroying', 'destroyed'])
            ->first();

        if ($deployment !== null) {
            UpdateDeploymentJob::dispatch($deployment->id, $sha);
        }

        return response()->json(['ok' => true]);
    }

    private function handleDeploymentDelete(Request $request): JsonResponse
    {
        if ((string) $request->input('ref_type') !== 'branch') {
            return response()->json(['ok' => true, 'skipped' => 'not a branch delete']);
        }

        $repo = $this->resolveRepositoryFromPayload($request);

        if ($repo !== null && $repo->is_active) {
            app(CiFailureIntake::class)->resolveBranch(
                $repo->slug,
                (string) $request->input('ref'),
                'branch_deleted',
            );
        }

        if ($repo === null || ! $repo->deployments_enabled) {
            return response()->json(['ok' => true, 'skipped' => 'deployments disabled or repo not found']);
        }

        $branch = (string) $request->input('ref');

        $deployment = BranchDeployment::where('repository_id', $repo->id)
            ->where('branch_name', $branch)
            ->whereNotIn('status', ['destroying', 'destroyed'])
            ->first();

        if ($deployment !== null) {
            DestroyDeploymentJob::dispatch($deployment->id);
        }

        return response()->json(['ok' => true]);
    }

    private function mayRequestReview(Request $request, AppService $github): bool
    {
        $commenter = (array) $request->input('comment.user', []);

        if ($this->isBotAuthor($commenter, $github)) {
            return false;
        }

        return $this->mayStartYak($request, $commenter);
    }

    /**
     * Whether the person behind a comment or review may start or steer Yak:
     * a linked Yak user or someone with write access to the repository.
     *
     * @param  array<string, mixed>  $user  the `user` object of the comment or review, or the webhook `sender`
     */
    private function mayStartYak(Request $request, array $user): bool
    {
        return app(AllowedPeople::class)->permits((string) $request->input('repository.full_name', ''), $user);
    }

    private function handleReviewThread(Request $request, AppService $github): JsonResponse
    {
        if ($request->input('action') !== 'resolved') {
            return response()->json(['ok' => true, 'skipped' => 'not a resolved thread']);
        }

        $repository = $this->resolveRepositoryFromPayload($request);
        $prNumber = (int) $request->input('pull_request.number');

        if ($repository === null || ! $repository->is_active) {
            return response()->json(['ok' => true, 'skipped' => 'repo not found']);
        }

        if (! $this->mayStartYak($request, (array) $request->input('sender', []))) {
            return response()->json(['ok' => true, 'skipped' => 'resolver is not allowed to start yak']);
        }

        $yakCommentIds = PrReviewComment::query()
            ->whereHas('review', fn ($query) => $query->where('pr_url', (string) $request->input('pull_request.html_url')))
            ->pluck('github_comment_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $threads = $github->listReviewThreads(
            (int) config('yak.channels.github.installation_id'),
            $repository->github_full_name,
            $prNumber,
        );

        $yakThreads = array_filter(
            $threads,
            fn (array $thread): bool => array_intersect($thread['comment_database_ids'], $yakCommentIds) !== [],
        );

        if ($yakThreads === []) {
            return response()->json(['ok' => true, 'skipped' => 'no yak threads on the PR']);
        }

        foreach ($yakThreads as $thread) {
            if (! $thread['is_resolved']) {
                return response()->json(['ok' => true, 'skipped' => 'yak threads still unresolved']);
            }
        }

        StartSecondRoundJob::dispatch($repository->id, $prNumber, 'threads_resolved');

        return response()->json(['ok' => true, 'dispatched' => true]);
    }

    /**
     * A `/yak check` or `/yak review` comment always gets an answer: the review itself, or a comment saying why none started.
     */
    private function answerReviewRequest(Request $request, int $prNumber): JsonResponse
    {
        $repository = $this->resolveRepositoryFromPayload($request);

        if ($repository === null) {
            return response()->json(['ok' => true, 'skipped' => 'repo not found']);
        }

        AnswerReviewRequestJob::dispatch($repository->id, $prNumber);

        return response()->json(['ok' => true, 'review_requested' => true]);
    }

    private function handleIssueComment(Request $request, AppService $github): JsonResponse
    {
        if ($request->input('action') !== 'created') {
            return response()->json(['ok' => true, 'skipped' => 'not a created comment']);
        }

        $issue = (array) $request->input('issue', []);

        if (! isset($issue['pull_request'])) {
            $comment = (array) $request->input('comment', []);

            return $this->dispatchIssueSummon($request, $comment, commentId: (int) ($comment['id'] ?? 0));
        }

        $routed = $this->routeThreadRepository($request, [(int) $request->input('issue.number')]);

        /** @var array<string, mixed> $commenter */
        $commenter = (array) $request->input('comment.user', []);

        if ($routed !== null && ! $routed->isPrimary) {
            if (app(YakCommenterAccess::class)->belongsOnGuestThread($commenter, $routed->thread)) {
                return $this->dispatchCommentSummon($request, $github);
            }

            return $this->handleSiblingFeedback($request, $github, $routed, (array) $request->input('comment', []), isReview: false, isReviewComment: false);
        }

        $prUrl = (string) data_get($request->all(), 'issue.pull_request.html_url', '');

        if (in_array(strtolower(trim((string) $request->input('comment.body', ''))), ['/yak check', '/yak review'], true)) {
            if (! $this->mayRequestReview($request, $github)) {
                return response()->json(['ok' => true, 'skipped' => 'commenter may not request a review']);
            }

            return $this->answerReviewRequest($request, (int) $request->input('issue.number'));
        }

        $root = $prUrl !== '' ? YakTask::followUpRootForPr($prUrl) : null;

        if ($root === null || $root->targets_external_pr) {
            if ($routed !== null && ! app(YakCommenterAccess::class)->belongsOnGuestThread($commenter, $routed->thread)) {
                return $this->handleSiblingFeedback($request, $github, $routed, (array) $request->input('comment', []), isReview: false, isReviewComment: false);
            }

            return $this->dispatchCommentSummon($request, $github);
        }

        if ($this->isHiddenFrom($commenter, $root)) {
            return $this->dispatchCommentSummon($request, $github);
        }

        return $this->processFollowUpComment($request, $github, $prUrl, isReviewComment: false);
    }

    /**
     * A top-level comment on a PR Yak did not open. Only a prefixed comment from
     * a person goes on; the job answers it either way.
     */
    private function dispatchCommentSummon(Request $request, AppService $github): JsonResponse
    {
        $comment = (array) $request->input('comment', []);

        /** @var array<string, mixed> $author */
        $author = (array) ($comment['user'] ?? []);

        if ($this->isBotAuthor($author, $github)) {
            return response()->json(['ok' => true, 'skipped' => 'yak authored comment']);
        }

        $body = (string) ($comment['body'] ?? '');

        if (app(FollowUpCommentParser::class)->parse($body) === null) {
            return response()->json(['ok' => true, 'skipped' => 'no yak prefix']);
        }

        if (! $this->mayStartYak($request, $author)) {
            return response()->json(['ok' => true, 'skipped' => 'commenter is not allowed to start yak']);
        }

        HandlePullRequestSummonJob::dispatch(
            repoFullName: (string) $request->input('repository.full_name', ''),
            prNumber: (int) $request->input('issue.number'),
            summonerLogin: (string) ($author['login'] ?? ''),
            issueCommentId: (int) ($comment['id'] ?? 0),
            issueCommentBody: $body,
        );

        return response()->json(['ok' => true, 'summon' => true]);
    }

    /**
     * A `/yak` summon on an issue, in its own text or in a comment. Anything else on an issue is left to the people there.
     *
     * @param  array<string, mixed>  $written  the issue or the comment that holds the text
     */
    private function dispatchIssueSummon(Request $request, array $written, ?int $commentId): JsonResponse
    {
        $instructions = app(FollowUpCommentParser::class)->parse((string) ($written['body'] ?? ''));

        if ($instructions === null) {
            return response()->json(['ok' => true, 'skipped' => 'no yak prefix']);
        }

        /** @var array<string, mixed> $author */
        $author = (array) ($written['user'] ?? []);
        $repoFullName = (string) $request->input('repository.full_name', '');

        // A bot is a no here, which covers Yak itself. The job asks GitHub about a person nobody asked about yet.
        if (app(AllowedPeople::class)->knownToPermit($repoFullName, $author) === false) {
            return response()->json(['ok' => true, 'skipped' => 'commenter is not allowed to start yak']);
        }

        HandleIssueSummonJob::dispatch(
            repoFullName: $repoFullName,
            githubRepoId: (int) $request->input('repository.id', 0),
            issue: [
                'number' => (int) $request->input('issue.number'),
                'title' => (string) $request->input('issue.title', ''),
                'body' => (string) $request->input('issue.body', ''),
                'url' => (string) $request->input('issue.html_url', ''),
            ],
            person: ['id' => (int) ($author['id'] ?? 0), 'login' => (string) ($author['login'] ?? '')],
            instructions: $instructions,
            commentId: $commentId,
            summonUrl: (string) ($written['html_url'] ?? $request->input('issue.html_url', '')),
        );

        return response()->json(['ok' => true, 'summon' => true]);
    }

    private function handlePullRequestReviewComment(Request $request, AppService $github): JsonResponse
    {
        if ($request->input('action') !== 'created') {
            return response()->json(['ok' => true, 'skipped' => 'not a created comment']);
        }

        $routed = $this->routeSiblingEvent($request, [(int) $request->input('pull_request.number')]);

        if ($routed !== null) {
            return $this->handleSiblingFeedback($request, $github, $routed, (array) $request->input('comment', []), isReview: false, isReviewComment: true);
        }

        $prUrl = (string) $request->input('pull_request.html_url', '');
        $root = $prUrl !== '' ? YakTask::followUpRootForPr($prUrl) : null;

        if ($root !== null && $this->isHiddenFrom((array) $request->input('comment.user', []), $root)) {
            return response()->json(['ok' => true, 'skipped' => 'private thread']);
        }

        return $this->processFollowUpComment($request, $github, $prUrl, isReviewComment: true);
    }

    /**
     * A submitted review is the unit of feedback: its summary body plus
     * every inline comment. The checks here are cheap and synchronous;
     * everything that touches the GitHub API or an LLM runs in
     * TriageReviewJob so the webhook answers inside GitHub's timeout.
     */
    private function handlePullRequestReview(Request $request, AppService $github): JsonResponse
    {
        if (! (bool) config('yak.followup.github_review_triage_enabled', true)) {
            return response()->json(['ok' => true, 'skipped' => 'review triage disabled']);
        }

        if ($request->input('action') !== 'submitted') {
            return response()->json(['ok' => true, 'skipped' => 'not a submitted review']);
        }

        $review = (array) $request->input('review', []);
        $reviewerLogin = (string) ($review['user']['login'] ?? '');

        /** @var array<string, mixed> $reviewer */
        $reviewer = (array) ($review['user'] ?? []);

        if ($this->isBotAuthor($reviewer, $github)) {
            return response()->json(['ok' => true, 'skipped' => 'yak authored review']);
        }

        $routed = $this->routeThreadRepository($request, [(int) $request->input('pull_request.number')]);
        $access = app(YakCommenterAccess::class);

        if ($routed !== null && ! $routed->isPrimary) {
            if ($access->belongsOnGuestThread($reviewer, $routed->thread)) {
                return $this->dispatchReviewSummon($request, $review);
            }

            return $this->handleSiblingFeedback($request, $github, $routed, $review, isReview: true, isReviewComment: false);
        }

        if (! $this->mayStartYak($request, $reviewer)) {
            return response()->json(['ok' => true, 'skipped' => 'reviewer is not allowed to start yak']);
        }

        $prUrl = (string) $request->input('pull_request.html_url', '');
        $task = $prUrl !== '' ? YakTask::followUpRootForPr($prUrl) : null;

        if ($task === null || $task->targets_external_pr) {
            if ($routed !== null && ! $access->belongsOnGuestThread($reviewer, $routed->thread)) {
                return $this->handleSiblingFeedback($request, $github, $routed, $review, isReview: true, isReviewComment: false);
            }

            return $this->dispatchReviewSummon($request, $review);
        }

        if ($this->isHiddenFrom($reviewer, $task)) {
            return $this->dispatchReviewSummon($request, $review);
        }

        if (! $task->prIsOpen()) {
            return response()->json(['ok' => true, 'skipped' => 'pr not open']);
        }

        $state = strtolower((string) ($review['state'] ?? ''));
        $body = (string) ($review['body'] ?? '');

        if ($state === 'approved' && trim($body) === '') {
            return response()->json(['ok' => true, 'skipped' => 'empty approval']);
        }

        TriageReviewJob::dispatch(
            taskId: $task->id,
            reviewId: (int) ($review['id'] ?? 0),
            prNumber: (int) ($task->pr_number ?? $request->input('pull_request.number') ?? $this->extractPrNumber($prUrl)),
            reviewState: $state,
            reviewBody: $body,
            reviewerLogin: $reviewerLogin,
            reviewNodeId: isset($review['node_id']) ? (string) $review['node_id'] : null,
        );

        return response()->json(['ok' => true]);
    }

    /**
     * A review on a PR Yak did not open, or whose own thread the reviewer cannot
     * see: the summon job answers it on the PR's guest thread.
     *
     * @param  array<string, mixed>  $review  the `review` object
     */
    private function dispatchReviewSummon(Request $request, array $review): JsonResponse
    {
        /** @var array<string, mixed> $reviewer */
        $reviewer = (array) ($review['user'] ?? []);

        if (! $this->mayStartYak($request, $reviewer)) {
            return response()->json(['ok' => true, 'skipped' => 'reviewer is not allowed to start yak']);
        }

        HandlePullRequestSummonJob::dispatch(
            repoFullName: (string) $request->input('repository.full_name', ''),
            prNumber: (int) $request->input('pull_request.number'),
            summonerLogin: (string) ($reviewer['login'] ?? ''),
            reviewId: (int) ($review['id'] ?? 0),
            reviewBody: (string) ($review['body'] ?? ''),
        );

        return response()->json(['ok' => true, 'summon' => true]);
    }

    /**
     * Whether the thread that owns this Yak PR is private and the commenter cannot see it.
     *
     * @param  array<string, mixed>  $commenter  the webhook `user` object
     */
    private function isHiddenFrom(array $commenter, YakTask $root): bool
    {
        $thread = $root->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($root->thread_id);

        return $thread !== null && app(YakCommenterAccess::class)->belongsOnGuestThread($commenter, $thread);
    }

    private function processFollowUpComment(Request $request, AppService $github, string $prUrl, bool $isReviewComment): JsonResponse
    {
        $comment = (array) $request->input('comment', []);
        $authorLogin = (string) ($comment['user']['login'] ?? '');

        /** @var array<string, mixed> $author */
        $author = (array) ($comment['user'] ?? []);

        if ($this->isBotAuthor($author, $github)) {
            return response()->json(['ok' => true, 'skipped' => 'yak authored comment']);
        }

        $instructions = app(FollowUpCommentParser::class)->parse((string) ($comment['body'] ?? ''));

        if ($instructions === null) {
            return response()->json(['ok' => true, 'skipped' => 'no yak prefix']);
        }

        if ($prUrl === '') {
            return response()->json(['ok' => true, 'skipped' => 'no pr url']);
        }

        $task = YakTask::followUpRootForPr($prUrl);

        if ($task === null) {
            return response()->json(['ok' => true, 'skipped' => 'no yak task for pr']);
        }

        if (! $this->mayStartYak($request, $author)) {
            return response()->json(['ok' => true, 'skipped' => 'commenter is not allowed to start yak']);
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $repoSlug = (string) ($request->input('repository.full_name') ?? Repository::githubNameFor((string) $task->repo));
        $commentId = (int) ($comment['id'] ?? 0);

        if ($installationId > 0 && $commentId > 0) {
            $github->addReaction($installationId, $repoSlug, $commentId, 'eyes', isReviewComment: $isReviewComment);
        }

        if (! $task->prIsOpen()) {
            if ($installationId > 0) {
                $prNumber = (int) ($task->pr_number ?? $this->extractPrNumber($prUrl));

                if ($prNumber > 0) {
                    $github->commentOnPullRequest(
                        $installationId,
                        $repoSlug,
                        $prNumber,
                        "This PR is already merged or closed, so I can't push more changes here. Open a new issue or task and I'll pick it up.",
                    );
                }
            }

            return response()->json(['ok' => true, 'skipped' => 'pr not open']);
        }

        $hadPending = FollowUpPendingComment::where('pr_url', $prUrl)->exists();

        FollowUpPendingComment::create([
            'yak_task_id' => $task->id,
            'pr_url' => $prUrl,
            'body' => $instructions,
            'author' => $authorLogin !== '' ? $authorLogin : null,
            'file' => $isReviewComment ? ($comment['path'] ?? null) : null,
            'line' => $isReviewComment ? ($comment['line'] ?? $comment['original_line'] ?? null) : null,
            'diff_hunk' => $isReviewComment ? ($comment['diff_hunk'] ?? null) : null,
            'github_comment_id' => $commentId ?: null,
        ]);

        if (! $hadPending) {
            FlushFollowUpBatchJob::dispatch($prUrl)
                ->delay(now()->addSeconds((int) config('yak.followup.github_batch_window_seconds', 60)));
        }

        return response()->json(['ok' => true]);
    }

    /**
     * GitHub marks App and integration accounts with `type: "Bot"`. Yak never
     * acts on a bot's review or comment: that covers its own output even when
     * the configured bot login drifts from the real App slug, and it keeps
     * third-party review bots from driving Yak.
     *
     * @param  array<string, mixed>  $user  the `user` object from a review or comment payload
     */
    private function isBotAuthor(array $user, AppService $github): bool
    {
        if ((string) ($user['type'] ?? '') === 'Bot') {
            return true;
        }

        $login = (string) ($user['login'] ?? '');

        if ($login === '') {
            return false;
        }

        $botLogin = $github->appBotLogin();

        if ($login === $botLogin) {
            return true;
        }

        if ($login . '[bot]' === $botLogin) {
            return true;
        }

        if ($botLogin . '[bot]' === $login) {
            return true;
        }

        return false;
    }

    private function extractPrNumber(string $prUrl): int
    {
        if (preg_match('#/pull/(\d+)#', $prUrl, $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    private function resolveRepositoryFromPayload(Request $request): ?Repository
    {
        return Repository::resolveFromGitHub(
            $request->input('repository.id') !== null ? (int) $request->input('repository.id') : null,
            (string) $request->input('repository.full_name'),
        );
    }

    /**
     * Track GitHub renames and transfers so inbound webhooks keep resolving.
     *
     * The GitHub-side coordinates move. A slug that mirrored the old GitHub
     * name is renamed to the new one (the old slug stays resolvable as an
     * alias); plain slugs are left alone. Preview hostnames, the clone path
     * and the stored sandbox snapshot keep their creation-time values.
     */
    private function handleRepositoryEvent(Request $request): JsonResponse
    {
        $action = (string) $request->input('action');

        if (! in_array($action, ['renamed', 'transferred', 'publicized', 'privatized'], true)) {
            return response()->json(['ok' => true, 'skipped' => "unhandled repository action: {$action}"]);
        }

        $repository = $this->resolveRepositoryFromPayload($request);

        if ($repository === null) {
            return response()->json(['ok' => true, 'skipped' => 'repo not registered']);
        }

        if (in_array($action, ['publicized', 'privatized'], true)) {
            if ($action === 'publicized') {
                app(RepositoryVisibility::class)->markPublic($repository);
            } else {
                $this->dispatchJob($request, 'refreshVisibility', [false]);
            }

            SyncRepositoryPeopleJob::dispatch($repository->id);

            return response()->json(['ok' => true, 'updated' => true]);
        }

        $newFullName = (string) $request->input('repository.full_name');

        if ($newFullName === '') {
            return response()->json(['ok' => true, 'skipped' => 'payload carries no full name']);
        }

        $previousFullName = $repository->github_full_name;
        $updates = ['github_full_name' => $newFullName];

        $cloneUrl = (string) $request->input('repository.clone_url');

        if ($cloneUrl !== '') {
            $updates['git_url'] = $cloneUrl;
        }

        if ($repository->github_repo_id === null) {
            $repoId = (int) $request->input('repository.id');

            if ($repoId > 0) {
                $updates['github_repo_id'] = $repoId;
            }
        }

        // A transfer changes which installation reaches the repository: the one in the config for the company's account, and
        // their own for a person on Yak. Any other account is a stranger's, and Yak does not follow the repository there.
        $installationId = (int) $request->input('installation.id');

        if ($installationId === (int) config('yak.channels.github.installation_id')) {
            $updates['github_installation_id'] = null;
        } elseif ($installationId > 0 && User::query()->where('github_id', (int) $request->input('repository.owner.id'))->exists()) {
            $updates['github_installation_id'] = $installationId;
        }

        $repository->update($updates);

        if (strcasecmp($repository->slug, $previousFullName) === 0) {
            app(RenameRepositorySlug::class)->handle($repository, $newFullName);
        }

        $this->dispatchJob($request, 'refreshVisibility', [true]);

        Log::info('GitHub repository ' . $action, [
            'repository_id' => $repository->id,
            'repository_slug' => $repository->slug,
            'from' => $previousFullName,
            'to' => $newFullName,
        ]);

        return response()->json(['ok' => true, 'updated' => true]);
    }

    private function handleReviewTrigger(Request $request, string $action): JsonResponse
    {
        $pr = (array) $request->input('pull_request', []);

        $repo = $this->resolveRepositoryFromPayload($request);

        if ($repo === null) {
            return response()->json(['ok' => true, 'skipped' => 'repo not registered or inactive']);
        }

        $enqueue = app(EnqueuePrReview::class);
        $skipCode = $enqueue->skipCode($repo, $pr);

        if ($skipCode !== null) {
            $enqueue->recordSkip($repo, $pr, $skipCode);

            return response()->json(['ok' => true, 'skipped' => $skipCode->message()]);
        }

        if ($action === 'review_requested' && app(StartSecondRound::class)->lastReviewStopped((string) ($pr['html_url'] ?? ''))) {
            return response()->json(['ok' => true, 'skipped' => 'last review stopped']);
        }

        $task = $action === 'review_requested'
            ? $enqueue->dispatchReReview($repo, $pr)
            : $enqueue->dispatch($repo, $pr, 'full');

        if ($task === null) {
            return response()->json(['ok' => true, 'skipped' => 'duplicate']);
        }

        return response()->json(['ok' => true, 'enqueued' => $task->id]);
    }
}
