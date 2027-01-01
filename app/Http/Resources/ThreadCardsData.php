<?php

namespace App\Http\Resources;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Http\Controllers\Settings\GitHubAccountController;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerGate;
use App\Services\Remote\RemoteAudience;
use App\Services\RepoClarificationResolver;
use App\Services\Tasks\TaskStopSummary;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\ThreadTasks;
use App\Services\Threads\ThreadTurns;

/**
 * The cards above the thread composer: the one thing that needs a person
 * before the thread goes on. The array shapes below are the source of
 * truth for the TypeScript types.
 *
 * @phpstan-import-type Notice from EarlyWarningData
 *
 * @phpstan-type ThreadCards array{
 *     repositoryQuestion: array{prompt: string, options: list<string>, selected: ?string, canAnswer: bool}|null,
 *     earlyWarning: Notice|null,
 *     coOwner: array<string, mixed>|null,
 *     stopped: array{kind: string, summary: string, detail: string|null, nextStep: string, isWaitingForSetup: bool, isSandboxOutOfMemory: bool, isRestartedForUpdate: bool, stoppedAt: string|null}|null,
 *     actions: array{canStop: bool, canRetry: bool, canCancel: bool, canMove: bool, moveTargets: list<string>, canRequestReview: bool, canRetryRender: bool},
 *     card: 'question'|'repository_question'|'early_warning'|'co_owner'|'stopped'|null,
 * }
 */
final class ThreadCardsData
{
    private const array NO_ACTIONS = ['canStop' => false, 'canRetry' => false, 'canCancel' => false, 'canMove' => false, 'moveTargets' => [], 'canRequestReview' => false, 'canRetryRender' => false];

    /**
     * @return ThreadCards
     */
    public static function for(Thread $thread, User $viewer, bool $isTimeBounded = false): array
    {
        $head = ThreadTasks::head($thread);

        if ($head === null || ! $thread->isOpen() || $thread->is_legacy) {
            return ['repositoryQuestion' => null, 'earlyWarning' => null, 'coOwner' => null, 'stopped' => null, 'actions' => self::NO_ACTIONS, 'card' => null];
        }

        $canDrive = app(ThreadAccess::class)->canDrive($viewer, $thread);
        $root = ThreadTasks::request($thread) ?? $head;
        $coOwnerRequest = ThreadTasks::coOwnerRequest($thread);
        $coOwner = CoOwnerPanelData::forRequest($coOwnerRequest, $viewer, $isTimeBounded, RemoteAudience::forThread($thread));

        $coOwnerCard = $coOwner === null ? null : [
            ...$coOwner,
            'connectUrl' => GitHubAccountController::connectUrl(route('threads.show', $thread, false)),
            'canDecide' => $canDrive,
            'viewerIsAsked' => $coOwnerRequest !== null && in_array($viewer->id, $coOwnerRequest->asked_user_ids, true),
        ];

        $earlyWarning = EarlyWarningData::forTask($root, $coOwnerRequest, $viewer);

        if ($earlyWarning !== null) {
            $earlyWarning['canPick'] = $earlyWarning['canPick'] && $canDrive;
        }
        $repositoryQuestion = self::repositoryQuestion($thread, $head, $canDrive);
        // A newer turn, also one that waits for its start, answers the stop of an earlier one.
        $isWorking = ThreadTurns::activeTurn($thread) !== null;
        $failedRun = $isWorking || $thread->blocked_reason !== null ? null : ThreadRequestStatus::failedLaterRun($thread, $head);
        $stopped = match (true) {
            $isWorking => null,
            $failedRun !== null => TaskStopSummary::forRun($failedRun),
            default => self::stopped($head),
        };
        $hasQuestion = $head->hasOpenQuestion();

        $card = match (true) {
            $hasQuestion => 'question',
            $repositoryQuestion !== null => 'repository_question',
            $earlyWarning !== null && $earlyWarning['state'] === 'shown' && $earlyWarning['canPick'] => 'early_warning',
            $coOwnerCard !== null && $coOwnerCard['status'] === CoOwnerRequestStatus::Pending->value => 'co_owner',
            $stopped !== null => 'stopped',
            default => null,
        };

        return [
            'repositoryQuestion' => $repositoryQuestion,
            'earlyWarning' => $earlyWarning,
            'coOwner' => $coOwnerCard,
            'stopped' => $stopped,
            'actions' => $canDrive ? self::actions($thread, $head, $coOwnerRequest, $isWorking, $failedRun) : self::NO_ACTIONS,
            'card' => $card,
        ];
    }

    /**
     * @return array{prompt: string, options: list<string>, selected: ?string, canAnswer: bool}|null
     */
    private static function repositoryQuestion(Thread $thread, YakTask $head, bool $canDrive): ?array
    {
        if ($thread->hasRepository() || $head->status === TaskStatus::Cancelled) {
            return null;
        }

        $options = RepoClarificationResolver::offeredOptions($head);

        if ($options === []) {
            return null;
        }

        $requested = request()->query('repo');

        return [
            'prompt' => 'Which repository is this for?',
            'options' => $options,
            'selected' => is_string($requested) && in_array($requested, $options, true) ? $requested : null,
            'canAnswer' => $canDrive,
        ];
    }

    /**
     * The repository question of the web page, a wider one than the app API's: it keeps the card when every offered
     * repository went inactive, and lists the other active repositories for "Another repository". Null when the page shows no such card.
     *
     * @return array{prompt: string, options: list<string>, otherOptions: list<string>, selected: ?string, canAnswer: bool}|null
     */
    public static function webRepositoryQuestion(Thread $thread, User $viewer): ?array
    {
        if ($thread->hasRepository() || ! $thread->isOpen() || $thread->is_legacy) {
            return null;
        }

        $head = ThreadTasks::head($thread);

        if ($head === null || $head->status === TaskStatus::Cancelled) {
            return null;
        }

        $offered = array_values(array_filter((array) ($head->clarification_options ?? []), 'is_string'));

        if ($offered === [] && ! RepoClarificationResolver::awaitingRepoChoice($head)) {
            return null;
        }

        /** @var list<string> $active */
        $active = Repository::selectable()->where('is_active', true)->orderBy('slug')->pluck('slug')->map(fn (mixed $slug): string => (string) $slug)->all();

        if ($active === []) {
            return null;
        }

        $options = RepoClarificationResolver::offeredOptions($head);
        $otherOptions = array_values(array_diff($active, $options));
        $requested = request()->query('repo');

        return [
            'prompt' => 'Which repository is this for?',
            'options' => $options,
            'otherOptions' => $otherOptions,
            'selected' => is_string($requested) && in_array($requested, $options, true) ? $requested : null,
            'canAnswer' => app(ThreadAccess::class)->canDrive($viewer, $thread),
        ];
    }

    /**
     * The head task stopped because its own co-owner request expired, not because of a request of an earlier task.
     */
    public static function isExpiredCoOwnerStop(YakTask $head): bool
    {
        return $head->status === TaskStatus::Expired
            && $head->coOwnerRequests()->latest('id')->first()?->status === CoOwnerRequestStatus::Expired;
    }

    /**
     * @return array{kind: string, summary: string, detail: string|null, nextStep: string, isWaitingForSetup: bool, isSandboxOutOfMemory: bool, isRestartedForUpdate: bool, stoppedAt: string|null}|null
     */
    private static function stopped(YakTask $head): ?array
    {
        if (self::isExpiredCoOwnerStop($head)) {
            return [
                'kind' => StopKind::NeedsYou->value,
                'summary' => 'Nobody decided within ' . CoOwnerGate::EXPIRY_DAYS . ' days, so Yak did not open the pull request.',
                'detail' => null,
                'nextStep' => 'Send a message to continue this work.',
                'isWaitingForSetup' => false,
                'isSandboxOutOfMemory' => false,
                'isRestartedForUpdate' => false,
                'stoppedAt' => null,
            ];
        }

        if ($head->status === TaskStatus::Cancelled) {
            return ['kind' => 'cancelled', 'summary' => 'This request was cancelled.', 'detail' => null, 'nextStep' => 'Start a new request to try again.', 'isWaitingForSetup' => false, 'isSandboxOutOfMemory' => false, 'isRestartedForUpdate' => false, 'stoppedAt' => null];
        }

        return TaskStopSummary::for($head);
    }

    /**
     * The same flags the thread page computes for the head task, plus the thread's own: stopping a turn,
     * and the pull request actions, which belong to the task that owns the pull request.
     *
     * @return array{canStop: bool, canRetry: bool, canCancel: bool, canMove: bool, moveTargets: list<string>, canRequestReview: bool, canRetryRender: bool}
     */
    private static function actions(Thread $thread, YakTask $head, ?CoOwnerRequest $coOwnerRequest, bool $isWorking, ?TaskRun $failedRun): array
    {
        $hasRepository = $thread->hasRepository();
        $head->setRelation('thread', $thread);
        $headActions = TaskDetailData::actions($head, $head, $coOwnerRequest, $head->parent_task_id !== null);
        $pullRequestTask = ThreadTasks::pullRequestTask($thread);
        // Its own instance, because it may read the pull request of the thread's primary row; the head's actions serve when it did not.
        $readsRowPullRequest = $pullRequestTask !== null && $pullRequestTask->pr_url !== $head->pr_url;
        $pullRequestActions = $pullRequestTask === null ? null : ($pullRequestTask->is($head) && ! $readsRowPullRequest ? $headActions : TaskDetailData::actions($pullRequestTask, $pullRequestTask, $coOwnerRequest, $pullRequestTask->parent_task_id !== null));

        return [
            'canStop' => $isWorking,
            'canRetry' => $hasRepository && ! $isWorking && ($headActions['canRetry'] || $failedRun !== null),
            'canCancel' => $headActions['canCancel'],
            'canMove' => $hasRepository && $headActions['canReroute'],
            'moveTargets' => $hasRepository ? array_values($headActions['rerouteTargets']) : [],
            'canRequestReview' => $hasRepository && ($pullRequestActions['canRequestReview'] ?? false),
            'canRetryRender' => $hasRepository && ($pullRequestActions['canRetryRender'] ?? false),
        ];
    }
}
