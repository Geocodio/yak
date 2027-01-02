<?php

namespace App\Http\Resources;

use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadSnooze;
use App\Models\ThreadStar;
use App\Models\User;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Teleport\TeleportPageState;
use App\Services\Threads\Preview\ThreadPreviewPanelState;
use App\Services\Threads\PullRequests\HeldWork;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadChangeTotals;

/**
 * Props of the `Threads/Show` page. The array shape below is the source of
 * truth for `resources/js/types/threads.ts`.
 */
final class ThreadPageData
{
    /**
     * @return array{
     *     thread: array{
     *         id: string,
     *         name: string,
     *         title: string,
     *         repo: string,
     *         kind: value-of<ThreadKind>,
     *         status: value-of<ThreadStatus>,
     *         visibility: value-of<ThreadVisibility>,
     *         branch: ?string,
     *         sandboxState: value-of<ThreadSandboxState>,
     *         runnerState: value-of<RunnerState>,
     *         ownerSide: value-of<ThreadOwnerSide>,
     *         blockedReason: ?value-of<ThreadBlockReason>,
     *         parentThreadId: ?string,
     *         rootThreadId: ?string,
     *         lastActivityAt: ?string,
     *         repositories: list<array{repo: string, role: value-of<RepositoryRole>, setupStatus: value-of<RepositorySetupStatus>}>,
     *         pullRequestCount: int,
     *         isOwner: bool,
     *         canShare: bool,
     *         canClaim?: true,
     *         canAssignOwner?: false,
     *         ownerName?: string,
     *         hasNothingToPublish?: true,
     *         isStarred: bool,
     *         snoozedUntil?: string,
     *         sharedWithCount: int,
     *         startedOnDevice: bool,
     *         sharedWorkStartedAt: ?string,
     *         preview: array{state: 'ready'|'sandbox_asleep'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot', url: ?string, host: ?string, repoLabel: string, canRestore: bool, safariFallback: bool, targets: list<array{threadId: string, title: string, kind: string, url: ?string, state: string, canRestore: bool}>, awakeCap: int, personAwakeCap: int, teleportCommand: ?string, port: ?int, coldStartCommand: ?string, apps: list<array{name: string, url: ?string, path: string, isDefault: bool}>, setup: array{intent: ?string, isRunning: bool, endedWithoutManifest: bool}},
     *         pullRequestOpening: ?array{state: 'opening'|'held'|'failed', error: ?string, at: ?string},
     *     },
     *     canDrive: bool,
     *     diffTotals: ?array{additions: int, deletions: int, filesCount: int},
     *     pullRequest: ?array{number: int, url: string},
     *     brief: ?array{text: string, kind: string, model: ?string, effort: ?string, startedAt: string, branch: ?string},
     *     publishWarning: bool,
     *     teleport: array{state: 'none'|'waiting'|'teleporting'|'on_device', ownerDevice: ?array{id: int, name: string}, ownerName: ?string, since: ?string, viewerIsOwner: bool, command: string, link: string, hasDevices: bool, runningTurn: bool, requestedRunningTurn: ?string, openTeleportState: ?string, failure: ?array{code: string, message: string}, heldEvents: list<array{id: int, kind: string, title: string, summary: string, pullRequestUrl: ?string, createdAt: string, isTinted: bool}>, environmentNote: ?string, environmentSwitches: list<array{from: string, to: string, at: string}>, environmentSwitch: ?array{from: string, to: string, at: string}, accountName: ?string, continuedFromThreadId: ?string, continuedFromTitle: ?string, canTeleport: bool},
     *     capacity: ?array{turns: array{used: int, limit: int}, sandboxes: array{used: int, limit: int}, share: array{used: int, limit: int}},
     *     publicRepoLimits?: array{repo: string, activeConnections: list<string>, hasHiddenConnections: bool, connectionsOff?: array{text: string, isSentryOn: bool}|null, connectionsSwitch?: array{turnedOnBy: string|null, isFromNextTurn: bool, canPress: bool}|null},
     * }
     */
    public static function build(Thread $thread, ?User $viewer): array
    {
        $access = app(ThreadAccess::class);
        $isOwner = $access->isOwner($viewer, $thread);
        $repositories = [];

        foreach ($thread->repositories as $repository) {
            $repositories[] = [
                'repo' => $repository->repo,
                'role' => $repository->role->value,
                'setupStatus' => $repository->shownSetupStatus()->value,
            ];
        }

        $page = [
            'thread' => [
                'id' => $thread->public_id,
                'name' => $thread->name,
                'title' => $thread->title,
                'repo' => $thread->repo,
                'kind' => $thread->kind->value,
                'status' => $thread->status->value,
                'visibility' => $thread->effectiveVisibility()->value,
                'branch' => $thread->branch,
                'sandboxState' => $thread->sandbox_state->value,
                'runnerState' => $thread->runner_state->value,
                'ownerSide' => $thread->owner_side->value,
                'blockedReason' => $thread->blocked_reason?->value,
                'parentThreadId' => self::publicIdOf($thread->parent_thread_id),
                'rootThreadId' => self::publicIdOf($thread->root_thread_id),
                'lastActivityAt' => $thread->last_activity_at?->toIso8601String(),
                'repositories' => $repositories,
                'pullRequestCount' => $thread->repositories->whereNotNull('pull_request_url')->where('role', '!=', RepositoryRole::Context)->count(),
                'isOwner' => $isOwner,
                'canShare' => $access->canShare($viewer, $thread),
                'isStarred' => $viewer !== null && ThreadStar::query()->where('user_id', $viewer->id)->where('thread_id', $thread->id)->exists(),
                'sharedWithCount' => $isOwner ? ThreadShare::query()->where('thread_id', $thread->root_thread_id ?? $thread->id)->count() : 0,
                'startedOnDevice' => $thread->owner_side === ThreadOwnerSide::Device,
                'sharedWorkStartedAt' => $thread->shared_work_started_at?->toIso8601String(),
                'preview' => app(ThreadPreviewPanelState::class)->build($thread, $viewer),
                'pullRequestOpening' => app(PullRequestOpening::class)->stateFor($thread),
            ],
            'canDrive' => $access->canDrive($viewer, $thread),
            'diffTotals' => self::diffTotals($thread, $storedTotals = ThreadDiffData::totals($thread)),
            'pullRequest' => self::pullRequest($thread),
            'brief' => self::brief($thread),
            'publishWarning' => $thread->effectiveVisibility() !== ThreadVisibility::Team,
            'teleport' => app(TeleportPageState::class)->for($thread, $viewer),
            'capacity' => self::capacity($thread),
        ];

        $snoozedUntil = $viewer === null || ! $thread->isOpen() ? null : ThreadSnooze::query()->where('user_id', $viewer->id)->where('thread_id', $thread->id)->where('snoozed_until', '>', now())->first()?->snoozed_until;

        if ($snoozedUntil !== null) {
            $page['thread']['snoozedUntil'] = $snoozedUntil->toIso8601String();
        }

        $owner = $thread->rootThread()->owner;

        // Only for a thread that Yak started or that somebody handed on: any other names its starter, who owns it.
        if ($owner !== null && ($thread->created_by_user_id === null || ($thread->rootThread()->former_owner_ids !== null && $owner->id !== $thread->created_by_user_id))) {
            $page['thread']['ownerName'] = $owner->name;
        }

        // Without a stored owner every teammate may share the thread, but only its starter gives it away.
        if ($page['thread']['canShare'] && ! $access->canAssignOwner($viewer, $thread)) {
            $page['thread']['canAssignOwner'] = false;
        }

        if ($access->canClaim($viewer, $thread)) {
            $page['thread']['canClaim'] = true;
        }

        if (self::hasNothingToPublish($thread, $storedTotals)) {
            $page['thread']['hasNothingToPublish'] = true;
        }

        if ($thread->hasPublicRepoLimits()) {
            $page['publicRepoLimits'] = PublicRepoLimitsData::for($thread->repo, $viewer, $thread);
        }

        return $page;
    }

    /**
     * Turn, sandbox and personal share counters; null when the thread has no account or an owner, or a limit is unset.
     *
     * @return array{turns: array{used: int, limit: int}, sandboxes: array{used: int, limit: int}, share: array{used: int, limit: int}}|null
     */
    private static function capacity(Thread $thread): ?array
    {
        $account = $thread->claudeAccount;
        $ownerId = $thread->effectiveOwnerUserId();
        $shareLimit = (int) config('yak.threads.person_awake_cap');

        if ($account === null || $ownerId === null || $account->max_concurrent_turns < 1 || $shareLimit < 1) {
            return null;
        }

        $sandboxes = app(SandboxCapacity::class);
        $servers = app(SandboxPlacement::class)->serversFor($thread);
        $sandboxLimit = $sandboxes->awakeCapFor($thread);

        if ($sandboxLimit < 1) {
            return null;
        }

        return [
            'turns' => ['used' => app(AccountConcurrency::class)->heldCount($account), 'limit' => $account->max_concurrent_turns],
            'sandboxes' => ['used' => array_sum(array_map($sandboxes->awakeCount(...), $servers)), 'limit' => $sandboxLimit],
            'share' => ['used' => $sandboxes->awakeCountFor($ownerId), 'limit' => $shareLimit],
        ];
    }

    /**
     * @param  ?array{additions: int, deletions: int, filesCount: int, pullRequestFilesCount: int}  $diffTotals
     * @return ?array{additions: int, deletions: int, filesCount: int}
     */
    private static function diffTotals(Thread $thread, ?array $diffTotals): ?array
    {
        if ($diffTotals === null) {
            return null;
        }

        $totals = ThreadChangeTotals::forThread($thread);

        return ['additions' => $totals['additions'], 'deletions' => $totals['deletions'], 'filesCount' => $totals['changedFiles'] + $diffTotals['filesCount'] - $diffTotals['pullRequestFilesCount']];
    }

    /**
     * Whether a pull request of the thread would be empty. Unknown, so false, without a diff and while the diff is older than
     * the last turn, whose changes wait to be stored or could not be read. Commits of a private family that wait for the
     * owner go out with the click on its main thread.
     *
     * @param  ?array{additions: int, deletions: int, filesCount: int, pullRequestFilesCount: int}  $diffTotals
     */
    private static function hasNothingToPublish(Thread $thread, ?array $diffTotals): bool
    {
        return ($diffTotals['pullRequestFilesCount'] ?? null) === 0
            && TaskRun::query()->where('thread_id', $thread->id)->where('finished_at', '>', $thread->diff()->value('captured_at'))->doesntExist()
            && app(HeldWork::class)->waitingFor($thread)->isEmpty();
    }

    /**
     * @return ?array{number: int, url: string}
     */
    public static function pullRequest(Thread $thread): ?array
    {
        $repository = self::pullRequestRepository($thread);

        return $repository === null ? null : ['number' => (int) $repository->pull_request_number, 'url' => (string) $repository->pull_request_url];
    }

    /**
     * The pull request of the web page: the shared value plus its state, which the app API does not carry.
     *
     * @return ?array{number: int, url: string, state: 'open'|'merged'|'closed'}
     */
    public static function webPullRequest(Thread $thread): ?array
    {
        $repository = self::pullRequestRepository($thread);

        if ($repository === null) {
            return null;
        }

        return [
            'number' => (int) $repository->pull_request_number,
            'url' => (string) $repository->pull_request_url,
            'state' => $repository->pull_request_state === 'merged' ? 'merged' : ($repository->pull_request_state === 'closed' ? 'closed' : 'open'),
        ];
    }

    private static function pullRequestRepository(Thread $thread): ?ThreadRepository
    {
        foreach ($thread->repositories as $repository) {
            if ($repository->role !== RepositoryRole::Context && $repository->pull_request_url !== null && $repository->pull_request_number !== null) {
                return $repository;
            }
        }

        return null;
    }

    /**
     * @return ?array{text: string, kind: string, model: ?string, effort: ?string, startedAt: string, branch: ?string}
     */
    private static function brief(Thread $thread): ?array
    {
        if ($thread->parent_thread_id === null || $thread->brief === null) {
            return null;
        }

        return [
            'text' => $thread->brief,
            'kind' => $thread->kind->value,
            'model' => $thread->model,
            'effort' => $thread->effort,
            'startedAt' => ($thread->created_at ?? now())->toIso8601String(),
            'branch' => $thread->branch,
        ];
    }

    private static function publicIdOf(?int $threadId): ?string
    {
        return $threadId === null ? null : Thread::query()->withoutGlobalScopes()->find($threadId, ['id', 'public_id'])?->public_id;
    }
}
