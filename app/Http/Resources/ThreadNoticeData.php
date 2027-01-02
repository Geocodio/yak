<?php

namespace App\Http\Resources;

use App\DataTransferObjects\SandboxReference;
use App\Enums\EvictionReason;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\GitOperations;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Scopes\VisibleTaskRunScope;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\ThreadAccountSwitch;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\PullRequests\HeldWork;
use App\Services\Threads\Repos\RepositorySetupProgress;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\UnpushedCommits;
use App\Support\SecretRedactor;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The one notice shown above the composer: a block on the thread's account or
 * sandbox, a guard stop, or a restore in progress. Null when nothing needs saying.
 *
 * @phpstan-import-type AccountOption from ThreadAccountSwitch
 *
 * @phpstan-type Notice array{accountSwitch?: array{suggestedId: ?int, options: list<AccountOption>}, kind: 'account_invalid'|'account_expired'|'usage_limit'|'waiting_for_account'|'waiting_for_sandbox'|'waiting_for_repository'|'repository_setup_failed'|'repository_became_public'|'credential_exposure'|'restore_failed'|'server_unreachable'|'guard_turns'|'guard_time'|'restoring'|'moved'|'push_failed'|'sandbox_deleted'|'publish_held'|'work_rescued', title: string, body: string, resetsAt: ?string, isOwnerOfAccount: bool, canContinue: bool, accountSettingsUrl: ?string, startOnOwnAccountUrl: ?string, repositoryUrl?: ?string, rescueCompareUrl?: ?string, canContinueAfterSetup?: bool, failedSetupRunUrl?: ?string, canPublish?: bool, server?: array{name: string, lostAt: string, savedAt: ?string, holdsOnlyCopy: bool, onlyOwner: ?string}, repo?: ?string, branch?: ?string, threadId?: ?string, threadTitle?: ?string, restoreSteps: list<array{key: string, label: string, detail: string, status: 'pending'|'running'|'done'|'failed', error: ?string, durationSeconds: ?float, outputTail: list<string>, exitCode: ?int}>, waiting: ?array{position: ?int, turnsRunning: int, turnsLimit: int, accountName: string, slots: list<array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}>, ownSlotsUsed: ?int, ownSlotsCap: ?int, stoppableThreadId: ?string, awakeCap: int, idleGraceMinutes: int, reason: 'person_share'|'global_cap'|'memory_floor'|null}}
 */
final class ThreadNoticeData
{
    /** Longer than a sandbox waits in the line in practice; later on the sandbox can be gone for another reason. */
    private const int REBUILD_SAID_HOURS = 6;

    /**
     * @return Notice|null
     */
    public static function for(Thread $thread, ?User $viewer = null): ?array
    {
        $account = $thread->claudeAccount;
        $accountName = $account !== null ? $account->nameFor($viewer) : 'the account';
        $sentenceAccountName = ucfirst($accountName);
        $isOwnerOfAccount = $viewer !== null && $account !== null && $account->owner_user_id === $viewer->id;
        $ownerName = $account?->owner?->name;
        $ownerFirstName = Str::before((string) $ownerName, ' ');

        if ($thread->close_reason === 'moved') {
            $moved = self::moved($thread, $viewer);

            if ($moved !== null) {
                return $moved;
            }
        }

        $parent = $thread->sandboxParent();

        // A turn that runs there stands still too, so the page says so also while nothing waits.
        if ($thread->blocked_reason === null && $thread->isOpen() && $parent?->blocked_reason === ThreadBlockReason::ServerUnreachable) {
            return self::for($parent, $viewer);
        }

        // A research sub-thread works in the sandbox of its parent, so its turn waits for the same block to go.
        if ($thread->blocked_reason === null
            && $parent?->blocked_reason === ThreadBlockReason::RestoreFailed
            && in_array(ThreadTurns::activeTurn($thread)?->turn_state, ThreadTurns::WAITING_STATES, true)) {
            $notice = self::for($parent, $viewer);

            if ($notice === null) {
                return null;
            }

            return [...$notice, 'body' => 'This sub-thread works in the sandbox of its main thread. Yak goes on here once that sandbox is back.', 'repo' => $parent->repo, 'branch' => $parent->branch];
        }

        $steps = self::restoreSteps($thread);
        $failedIndex = array_search('failed', array_column($steps, 'status'), true);

        if ($thread->blocked_reason !== null) {
            [$title, $body] = match ($thread->blocked_reason) {
                ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired => self::accountProblem($thread->blocked_reason, $accountName, $isOwnerOfAccount, $ownerFirstName, ThreadAccountSwitch::isPossible($thread, $viewer)),
                ThreadBlockReason::UsageLimit => ['Usage limit reached', "{$sentenceAccountName} has used its Claude limit for now. Messages you send now start when the limit resets."],
                ThreadBlockReason::WaitingForAccount => ['Waiting for the account', "{$sentenceAccountName} is running its maximum number of turns. " . self::queuePositionSentence($thread) . 'Yak starts this one as soon as a slot frees up. Your message is saved and nothing needs doing.'],
                ThreadBlockReason::WaitingForSandbox => ['Waiting for a free sandbox', self::allInUseSentence($thread) . ' Yak stops a paused one after ' . (int) config('yak.threads.eviction_grace_minutes') . ' idle minutes and starts this one soon. Your message is saved and nothing needs doing.'],
                ThreadBlockReason::WaitingForRepository, ThreadBlockReason::RepositorySetupFailed => ['Waiting for repository setup', RepositorySetupProgress::waitingNotice(Repository::query()->where('slug', $thread->repo)->first(), $thread->repo)],
                ThreadBlockReason::RepositoryBecamePublic => RepositoryMix::isRefusedSubThread($thread)
                    ? ['This sub-thread cannot work here', RepositoryMix::SUB_THREADS_STAY]
                    : ['Stopped: the repository is public now', str_replace(':repo', $thread->repo, ThreadActionRefused::REPOSITORY_BECAME_PUBLIC_SENTENCE)],
                ThreadBlockReason::CredentialExposure => ['A credential was exposed', 'A secret showed up where it should not, so Yak stopped this thread. Replace the secret and ask an admin to check the thread before it continues.'],
                ThreadBlockReason::RestoreFailed => ['Rebuilding the sandbox stopped' . ($failedIndex !== false ? ' at step ' . ($failedIndex + 1) : ''), 'Your message is saved. Yak reads it once the sandbox is back.'],
                ThreadBlockReason::ServerUnreachable => ['The server of this sandbox does not answer', self::lostServerText($thread, $viewer)],
            };

            $notice = self::notice($thread->blocked_reason->value, $title, $body, $isOwnerOfAccount, false, $steps, $thread->blocked_reason === ThreadBlockReason::UsageLimit ? self::usageResetsAt($thread) : null, self::waiting($thread, $viewer, $accountName));

            if ($viewer !== null && in_array($thread->blocked_reason, [ThreadBlockReason::UsageLimit, ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired], true) && ThreadAccountSwitch::isPossible($thread, $viewer)) {
                $options = app(ThreadAccountSwitch::class)->options($thread, $viewer);
                $notice['accountSwitch'] = ['suggestedId' => ThreadAccountSwitch::suggestedId($options), 'options' => $options];
            }

            $isRepositoryBlock = in_array($thread->blocked_reason, [ThreadBlockReason::WaitingForRepository, ThreadBlockReason::RepositorySetupFailed], true);

            if ($thread->blocked_reason === ThreadBlockReason::ServerUnreachable) {
                $holdsOnlyCopy = app(LostServers::class)->holdsOnlyCopy($thread);
                $notice['server'] = ['name' => $thread->sandboxServer(), 'lostAt' => ($thread->blocked_at ?? now())->toIso8601String(), 'savedAt' => $thread->work_saved_at?->toIso8601String(), 'holdsOnlyCopy' => $holdsOnlyCopy, 'onlyOwner' => $holdsOnlyCopy && ! app(LostServers::class)->mayGiveUpOnlyCopy($thread, $viewer) ? ThreadPublishGuard::ownerFirstName($thread) : null];
            }

            $notice['repositoryUrl'] = $isRepositoryBlock ? route('repos.edit', $thread->repo) : null;

            if ($isRepositoryBlock) {
                $setup = self::repositorySetup($thread, $viewer);
                $notice['canContinueAfterSetup'] = $setup['canContinueAfterSetup'];
                $notice['failedSetupRunUrl'] = $setup['failedSetupRunUrl'];
            }

            return $notice;
        }

        $guardKind = self::guardKind($thread);

        if ($guardKind !== null) {
            $title = $guardKind === 'guard_turns'
                ? 'Paused at ' . (int) TaskRun::query()->where('thread_id', $thread->id)->latest('id')->value('assistant_turns') . ' steps'
                : 'Paused after ' . self::duration((int) config('yak.threads.turn_wall_clock_minutes'));

            return self::notice($guardKind, $title, 'Yak keeps everything it has done so far. Keep going picks up exactly where it stopped, in this thread.', $isOwnerOfAccount, true, $steps);
        }

        if ($thread->sandbox_state === ThreadSandboxState::Starting && $steps !== [] && collect($steps)->contains(fn (array $step): bool => $step['status'] !== 'done')) {
            return self::notice('restoring', 'Rebuilding the sandbox', self::leftLostServer($thread)
                ? 'The new sandbox starts from the work that is on GitHub. Your conversation is safe, and your message is saved.'
                : 'The old sandbox was removed to free disk. Your branch, changes and conversation are safe, and your message is saved.', $isOwnerOfAccount, false, $steps);
        }

        $held = self::heldWork($thread, $viewer);

        if ($held !== null) {
            return $held;
        }

        if ($thread->sandbox_deleted_unchecked_reason !== null) {
            return self::notice('sandbox_deleted', 'Sandbox deleted without a check', $thread->sandbox_deleted_unchecked_reason, $isOwnerOfAccount, false, $steps);
        }

        // Once the owner agreed, held commits are on their way.
        $hasFailedPush = $thread->unpushed_commits_error !== null && $thread->unpushed_commits_error !== ThreadPublishGuard::HELD_MESSAGE;
        $isWorking = $hasFailedPush && (ThreadTurns::activeTurn($thread) !== null || ThreadComposerData::savingSince($thread) !== null);

        // The push at the end of a turn tries again, so a network error is news only when it is still there after that.
        if ($hasFailedPush && ! ($isWorking && GitOperations::isNetworkError($thread->unpushed_commits_error))) {
            $sweepRetries = $thread->unpushed_commits_attempts < UnpushedCommits::SWEEP_ATTEMPTS && in_array($thread->sandbox_state, [ThreadSandboxState::Running, ThreadSandboxState::Paused], true);
            $retry = match (true) {
                $isWorking => 'Yak tries again at the end of this turn.',
                $sweepRetries => 'It will try again.',
                default => 'Yak tries again at the end of the next turn.',
            };

            $hint = str_contains($thread->unpushed_commits_error, '`workflows` permission')
                ? ' The commits change a GitHub Actions workflow, which needs the Workflows permission (Read and write) on the Yak GitHub App. Grant it in the app settings and accept it on the installation.'
                : '';

            return self::notice('push_failed', 'Commits not pushed to GitHub', "Yak could not push the latest commits to GitHub. {$retry}{$hint} {$thread->unpushed_commits_error}", $isOwnerOfAccount, false, $steps);
        }

        return $thread->wip_rescue === null ? null : self::workRescued($thread->wip_rescue);
    }

    /** The web shows the same sentences with the times of the reader's own clock, from `server`. */
    private static function lostServerText(Thread $thread, ?User $viewer): string
    {
        $time = fn (?CarbonInterface $at): string => ($at ?? now())->isToday() ? "{$at?->format('H:i')} UTC" : "{$at?->format('j M, H:i')} UTC";
        $lost = "Yak lost contact with {$thread->sandboxServer()} at {$time($thread->blocked_at)}. If it comes back, this thread continues by itself.";

        if (app(LostServers::class)->holdsOnlyCopy($thread)) {
            return "{$lost} " . LostServers::onlyCopyWarning($thread) . (app(LostServers::class)->mayGiveUpOnlyCopy($thread, $viewer) ? '' : ' ' . LostServers::onlyOwnerSentence($thread));
        }

        $start = $thread->work_saved_at === null
            ? 'from the branch as it is on GitHub. Changes that were not pushed are lost.'
            : "from the last saved work ({$time($thread->work_saved_at)}). Changes after that are lost.";

        return "{$lost} You can also rebuild the sandbox on another server {$start}";
    }

    /** Whether the sandbox that is made now replaces one that was given up with its server. */
    private static function leftLostServer(Thread $thread): bool
    {
        $leftAt = max([0, ...array_values($thread->left_sandbox_servers ?? [])]);

        return $leftAt >= now()->subHours(self::REBUILD_SAID_HOURS)->getTimestamp();
    }

    /**
     * Commits of a private thread that wait for its owner. The main thread asks for the whole family, a sub-thread says
     * where the question is.
     *
     * @return Notice|null
     */
    private static function heldWork(Thread $thread, ?User $viewer): ?array
    {
        $waiting = app(HeldWork::class)->waitingFor($thread);

        if ($waiting->isEmpty()) {
            return null;
        }

        $publishes = $viewer !== null && $viewer->id === $thread->effectiveOwnerUserId() ? 'you publish' : ThreadPublishGuard::ownerName($thread) . ' publishes';

        if ($thread->isChild()) {
            $notice = self::notice('publish_held', 'Not on GitHub yet', 'The main thread is private, so this work is committed and waits in its sandbox. ' . ucfirst($publishes) . ' the work of all sub-threads from the main thread.', false, false, []);

            return [...$notice, 'canPublish' => false];
        }

        $names = $waiting->reject(fn (Thread $held): bool => $held->is($thread))->map(fn (Thread $held): string => $held->title !== '' ? $held->title : $held->name)->values()->all();
        $branches = $waiting->count() === 1 ? '1 branch' : "{$waiting->count()} branches";
        $whose = $names === [] ? 'Its commits wait' : 'The work of ' . Arr::join($names, ', ', ' and ') . ($waiting->count() > count($names) ? ' and of this thread' : '') . ' waits';
        $canPublish = app(ThreadAccess::class)->canPublish($viewer, $thread);
        $title = $canPublish ? "Publish {$branches} to GitHub?" : ($waiting->count() === 1 ? "{$branches} is not on GitHub yet" : "{$branches} are not on GitHub yet");
        $notice = self::notice('publish_held', $title, "This thread is private. {$whose} in the sandbox until {$publishes} it. Yak then pushes everything and opens the pull requests.", false, false, []);

        return [...$notice, 'canPublish' => $canPublish];
    }

    /**
     * Yak's last commits conflicted with new commits on the thread branch and were saved on a sibling branch.
     *
     * @param  array{repo: string, branch: string, rescue_branch: string, remote_commit: string, at: string}  $rescue
     * @return Notice
     */
    private static function workRescued(array $rescue): array
    {
        $fullName = Repository::query()->where('slug', $rescue['repo'])->value('github_full_name');
        $notice = self::notice('work_rescued', 'Saved on a separate branch', "Yak's last commits conflicted with new commits on {$rescue['branch']}. They are saved on {$rescue['rescue_branch']}.", false, false, []);
        $notice['rescueCompareUrl'] = $fullName === null ? null : "https://github.com/{$fullName}/compare/" . rawurlencode($rescue['branch']) . '...' . rawurlencode($rescue['rescue_branch']);

        return $notice;
    }

    /**
     * What the repository setup notice offers: continuing the stopped head task once setup finishes,
     * and the failed setup run to read.
     *
     * @return array{canContinueAfterSetup: bool, failedSetupRunUrl: ?string}
     */
    private static function repositorySetup(Thread $thread, ?User $viewer): array
    {
        $repository = Repository::query()->where('slug', $thread->repo)->first();
        $head = $thread->headTask();
        $failedSetupTask = $repository?->setup_status === 'failed' && $repository->setup_task_id !== null
            ? YakTask::query()->withoutGlobalScopes()->find($repository->setup_task_id)
            : null;

        return [
            'canContinueAfterSetup' => $repository !== null
                && empty($repository->sandbox_snapshot)
                && $head !== null
                && in_array($head->status, [TaskStatus::Failed, TaskStatus::Expired], true)
                && $head->resume_after_setup_at === null
                && app(ThreadAccess::class)->canDrive($viewer, $thread),
            'failedSetupRunUrl' => $failedSetupTask === null ? null : route('repos.runs.show', [$repository, $failedSetupTask]),
        ];
    }

    /**
     * The closed thread of a request that moved on: where it went, or that it waits for a repository answer.
     *
     * @return Notice|null
     */
    private static function moved(Thread $thread, ?User $viewer): ?array
    {
        $next = Thread::query()->withoutGlobalScopes()->where('continued_from_thread_id', $thread->id)->latest('id')->first();

        if ($next === null) {
            return null;
        }

        if (! app(ThreadAccess::class)->canSee($viewer, $next)) {
            $notice = self::notice('moved', 'Moved', 'This request continues in a new thread.', false, false, []);
            $notice['repo'] = null;
            $notice['threadId'] = null;
            $notice['threadTitle'] = null;

            return $notice;
        }

        $repo = $next->hasRepository() ? $next->repo : null;
        $notice = self::notice('moved', $repo === null ? 'Moved: waiting for a repository' : "Moved to {$repo}", 'This request continues in a new thread.', false, false, []);
        $notice['repo'] = $repo;
        $notice['threadId'] = $next->public_id;
        $notice['threadTitle'] = $next->title;

        return $notice;
    }

    private static function queuePositionSentence(Thread $thread): string
    {
        $run = TaskRun::query()
            ->where('thread_id', $thread->id)
            ->where('turn_state', TurnState::WaitingForAccount)
            ->latest('id')
            ->first();

        $position = $run !== null ? app(AccountConcurrency::class)->position($run) : 0;

        return $position > 0 ? "You are number {$position} in line. " : '';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function accountProblem(ThreadBlockReason $reason, string $accountName, bool $isOwnerOfAccount, string $ownerFirstName, bool $canSwitch): array
    {
        $verb = $reason === ThreadBlockReason::AccountExpired ? 'has expired' : 'was rejected by Claude';

        if ($isOwnerOfAccount) {
            return [
                $reason === ThreadBlockReason::AccountExpired ? 'Your token has expired' : 'Your token stopped working',
                ucfirst($accountName) . " {$verb}, so Yak stopped this thread. Replace the secret and the thread picks up where it left off. Yak never switches to another account on its own.",
            ];
        }

        $owner = $ownerFirstName !== '' ? $ownerFirstName : 'the account owner';

        return [
            ucfirst($owner) . "'s token " . ($reason === ThreadBlockReason::AccountExpired ? 'has expired' : 'stopped working'),
            ucfirst($accountName) . ", the account this thread runs on, {$verb}. Only {$owner} can replace it, and Yak already told them. This thread continues once they do. To keep going now, " . ($canSwitch ? 'switch this thread to another account.' : 'start a new thread on your own account.'),
        ];
    }

    /**
     * @param  list<array{key: string, label: string, detail: string, status: 'pending'|'running'|'done'|'failed', error: ?string, durationSeconds: ?float, outputTail: list<string>, exitCode: ?int}>  $steps
     * @param  array{position: ?int, turnsRunning: int, turnsLimit: int, accountName: string, slots: list<array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}>, ownSlotsUsed: ?int, ownSlotsCap: ?int, stoppableThreadId: ?string, awakeCap: int, idleGraceMinutes: int, reason: 'person_share'|'global_cap'|'memory_floor'|null}|null  $waiting
     * @return array{kind: 'account_invalid'|'account_expired'|'usage_limit'|'waiting_for_account'|'waiting_for_sandbox'|'waiting_for_repository'|'repository_setup_failed'|'repository_became_public'|'credential_exposure'|'restore_failed'|'server_unreachable'|'guard_turns'|'guard_time'|'restoring'|'moved'|'push_failed'|'sandbox_deleted'|'publish_held'|'work_rescued', title: string, body: string, resetsAt: ?string, isOwnerOfAccount: bool, canContinue: bool, accountSettingsUrl: ?string, startOnOwnAccountUrl: ?string, repo?: ?string, branch?: ?string, threadId?: ?string, threadTitle?: ?string, restoreSteps: list<array{key: string, label: string, detail: string, status: 'pending'|'running'|'done'|'failed', error: ?string, durationSeconds: ?float, outputTail: list<string>, exitCode: ?int}>, waiting: ?array{position: ?int, turnsRunning: int, turnsLimit: int, accountName: string, slots: list<array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}>, ownSlotsUsed: ?int, ownSlotsCap: ?int, stoppableThreadId: ?string, awakeCap: int, idleGraceMinutes: int, reason: 'person_share'|'global_cap'|'memory_floor'|null}}
     */
    private static function notice(string $kind, string $title, string $body, bool $isOwnerOfAccount, bool $canContinue, array $steps, ?string $resetsAt = null, ?array $waiting = null): array
    {
        $isAccountProblem = in_array($kind, ['account_invalid', 'account_expired', 'credential_exposure'], true);

        /** @var 'account_invalid'|'account_expired'|'usage_limit'|'waiting_for_account'|'waiting_for_sandbox'|'waiting_for_repository'|'repository_setup_failed'|'repository_became_public'|'credential_exposure'|'restore_failed'|'server_unreachable'|'guard_turns'|'guard_time'|'restoring'|'moved'|'push_failed'|'sandbox_deleted'|'publish_held'|'work_rescued' $kind */
        return [
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'resetsAt' => $resetsAt,
            'isOwnerOfAccount' => $isOwnerOfAccount,
            'canContinue' => $canContinue,
            'accountSettingsUrl' => $isAccountProblem && $isOwnerOfAccount ? route('settings.claude-accounts') : null,
            'startOnOwnAccountUrl' => ($isAccountProblem || $kind === 'usage_limit') ? route('threads.new') : null,
            'restoreSteps' => in_array($kind, ['restoring', 'restore_failed'], true) ? $steps : [],
            'waiting' => $waiting,
        ];
    }

    /**
     * @return list<array{key: string, label: string, detail: string, status: 'pending'|'running'|'done'|'failed', error: ?string, durationSeconds: ?float, outputTail: list<string>, exitCode: ?int}>
     */
    private static function restoreSteps(Thread $thread): array
    {
        $steps = [];
        $slugs = [$thread->repo, ...$thread->repositories->pluck('repo')->all()];
        $secrets = [];

        foreach (Repository::query()->whereIn('slug', $slugs)->get() as $repository) {
            array_push($secrets, ...array_map('strval', array_values($repository->build_credentials ?? [])));
        }

        foreach ($thread->restoreSteps as $step) {
            if ($step->step === RestoreStepName::SetUpExtraRepositories && $step->status === RestoreStepStatus::Skipped) {
                continue;
            }

            $copy = self::stepCopy($step->step);
            $error = $step->error === null ? null : SecretRedactor::redactExact($step->error, $secrets);
            $output = $step->output === null ? null : SecretRedactor::redactExact($step->output, $secrets);
            $lines = $output === null ? [] : array_values(array_filter(preg_split('/\R/', rtrim($output)) ?: [], fn (string $line): bool => $line !== ''));

            $steps[] = [
                'key' => $step->step->value,
                'label' => $copy['label'],
                'detail' => $copy['detail'],
                'status' => match ($step->status) {
                    RestoreStepStatus::Pending => 'pending',
                    RestoreStepStatus::Running => 'running',
                    RestoreStepStatus::Succeeded, RestoreStepStatus::Skipped => 'done',
                    RestoreStepStatus::Failed => 'failed',
                },
                'error' => $error,
                'durationSeconds' => $step->started_at !== null && $step->finished_at !== null ? (float) $step->started_at->diffInSeconds($step->finished_at, true) : null,
                'outputTail' => array_slice($lines, -5),
                'exitCode' => $error !== null && preg_match('/exit code (\d+)/i', $error, $match) === 1 ? (int) $match[1] : null,
            ];
        }

        return $steps;
    }

    /**
     * @return array{label: string, detail: string}
     */
    private static function stepCopy(RestoreStepName $step): array
    {
        return match ($step) {
            RestoreStepName::CreateSandbox => ['label' => 'Clone the repo template', 'detail' => 'Starts a fresh sandbox from the repository template.'],
            RestoreStepName::CheckoutBranch => ['label' => 'Check out the thread branch', 'detail' => 'Puts your branch and saved changes back.'],
            RestoreStepName::RunSetupScript => ['label' => 'Run .yak/setup.sh', 'detail' => 'Installs what the repository needs to run.'],
            RestoreStepName::RunRefreshTriggers => ['label' => 'Run the refresh triggers', 'detail' => 'Refreshes dependencies when their lock files changed.'],
            RestoreStepName::SetUpExtraRepositories => ['label' => 'Set up the extra repositories', 'detail' => 'Clones the other repositories of this thread.'],
            RestoreStepName::RestoreSessionFiles => ['label' => 'Restore the conversation', 'detail' => 'Gives Yak its saved session and shared files back.'],
            RestoreStepName::PrepareEnvironment => ['label' => 'Start Yak', 'detail' => 'Starts the runner so your message can be read.'],
        };
    }

    /**
     * Queue position and capacity behind a waiting notice; null for every other notice.
     *
     * @return array{position: ?int, turnsRunning: int, turnsLimit: int, accountName: string, slots: list<array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}>, ownSlotsUsed: ?int, ownSlotsCap: ?int, stoppableThreadId: ?string, awakeCap: int, idleGraceMinutes: int, reason: 'person_share'|'global_cap'|'memory_floor'|null}|null
     */
    private static function waiting(Thread $thread, ?User $viewer, string $accountName): ?array
    {
        $account = $thread->claudeAccount;
        $concurrency = app(AccountConcurrency::class);
        $turnsRunning = $account !== null ? $concurrency->heldCount($account) : 0;
        $turnsLimit = $account !== null ? $account->max_concurrent_turns : 0;

        if ($thread->blocked_reason === ThreadBlockReason::WaitingForAccount) {
            $run = TaskRun::query()->where('thread_id', $thread->id)->where('turn_state', TurnState::WaitingForAccount)->latest('id')->first();
            $position = $run !== null ? $concurrency->position($run) : 0;

            return self::waitingProps($position > 0 ? $position : null, $turnsRunning, $turnsLimit, $accountName, $account === null ? [] : self::accountSlots($account, $thread, $viewer), null, null, null);
        }

        if ($thread->blocked_reason !== ThreadBlockReason::WaitingForSandbox) {
            return null;
        }

        $capacity = app(SandboxCapacity::class);
        $servers = app(SandboxPlacement::class)->serversFor($thread);
        $ownerId = $thread->effectiveOwnerUserId();
        $ownCap = (int) config('yak.threads.person_awake_cap');
        $ownUsed = $ownerId !== null ? $capacity->awakeCountFor($ownerId) : null;
        $reason = $capacity->needsEviction($thread);
        $isShareFull = $reason === EvictionReason::PersonShare && $ownUsed !== null && $ownCap > 0 && $ownUsed >= $ownCap;
        // A share counts over all servers, so its card also lists the sandboxes of the owner on the other ones.
        $awake = $capacity->awakeSlots()->filter(fn (Thread $slot): bool => in_array($slot->sandboxServer(), $servers, true)
            || ($isShareFull && (int) $slot->getAttribute('effective_owner_id') === $ownerId));
        $startedAt = TaskRun::query()->withoutGlobalScope(VisibleTaskRunScope::class)->whereIn('thread_id', $awake->pluck('id'))->where('turn_state', TurnState::Running)->pluck('started_at', 'thread_id');
        $slots = [];

        foreach ($awake as $slot) {
            $slots[] = self::slot($slot, (int) $slot->getAttribute('effective_owner_id'), $startedAt->get($slot->id), $thread, $viewer);
        }

        $position = $thread->blocked_at === null ? null : Thread::query()->withoutGlobalScopes()
            ->where('blocked_reason', ThreadBlockReason::WaitingForSandbox->value)
            ->where('blocked_at', '<=', $thread->blocked_at)
            ->count();

        $stoppable = $isShareFull && $viewer !== null && $ownerId === $viewer->id ? $capacity->evictionCandidate($thread, EvictionReason::PersonShare) : null;

        return [
            ...self::waitingProps($position, $turnsRunning, $turnsLimit, $accountName, $slots, $isShareFull ? $ownUsed : null, $isShareFull ? $ownCap : null, $stoppable?->public_id, $reason),
            'awakeCap' => $capacity->awakeCapFor($thread),
            ...(count($servers) > 1 ? ['servers' => count($servers)] : []),
        ];
    }

    /** Names the servers only when more than one of them takes threads, or the thread is tied to another one. */
    private static function allInUseSentence(Thread $thread): string
    {
        $placement = app(SandboxPlacement::class);
        $servers = $placement->serversFor($thread);
        $places = app(SandboxCapacity::class)->awakeCapFor($thread);

        $where = match (true) {
            count($servers) > 1 => ' sandboxes on ' . count($servers) . ' servers',
            $servers[0] !== SandboxReference::LOCAL => " sandboxes on {$servers[0]}",
            count($placement->serversTakingThreads()) > 1 => ' sandboxes on the main server',
            default => ' thread sandboxes',
        };

        return "All {$places}{$where} are in use.";
    }

    /**
     * The threads whose turns run on the account now. They fill the same list as the awake sandboxes.
     *
     * @return list<array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}>
     */
    private static function accountSlots(ClaudeAccount $account, Thread $thread, ?User $viewer): array
    {
        $startedAt = TaskRun::query()->withoutGlobalScope(VisibleTaskRunScope::class)->where('claude_account_id', $account->id)->whereNotNull('account_slot_held_at')->whereNotNull('thread_id')->pluck('started_at', 'thread_id');

        $slots = [];

        foreach (Thread::query()->withoutGlobalScopes()->whereIn('id', $startedAt->keys())->orderBy('id')->get() as $slot) {
            $slots[] = [...self::slot($slot, (int) $slot->effectiveOwnerUserId(), $startedAt->get($slot->id), $thread, $viewer), 'state' => 'running', 'idleMinutes' => null];
        }

        return $slots;
    }

    /**
     * One row of the waiting card. A thread the viewer cannot open has no id and no title here.
     *
     * @return array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}
     */
    private static function slot(Thread $slot, int $ownerId, ?CarbonInterface $startedAt, Thread $thread, ?User $viewer): array
    {
        $isPaused = $slot->sandbox_state === ThreadSandboxState::Paused;
        $canOpen = $viewer !== null && Gate::forUser($viewer)->allows('view', $slot);

        return [
            'state' => $isPaused ? 'paused' : 'running',
            'idleMinutes' => $isPaused && $slot->last_activity_at !== null ? (int) $slot->last_activity_at->diffInMinutes(now(), true) : null,
            'isMine' => $viewer !== null && $ownerId === $viewer->id,
            'isThis' => $slot->id === $thread->id,
            'isOfOwner' => $ownerId !== 0 && $ownerId === $thread->effectiveOwnerUserId(),
            'threadId' => $canOpen ? $slot->public_id : null,
            'title' => $canOpen ? $slot->title : null,
            'runningSeconds' => $startedAt === null ? null : (int) $startedAt->diffInSeconds(now(), true),
        ];
    }

    /**
     * @param  list<array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}>  $slots
     * @return array{position: ?int, turnsRunning: int, turnsLimit: int, accountName: string, slots: list<array{state: 'running'|'paused', idleMinutes: ?int, isMine: bool, isThis: bool, isOfOwner: bool, threadId: ?string, title: ?string, runningSeconds: ?int}>, ownSlotsUsed: ?int, ownSlotsCap: ?int, stoppableThreadId: ?string, awakeCap: int, idleGraceMinutes: int, reason: 'person_share'|'global_cap'|'memory_floor'|null}
     */
    private static function waitingProps(?int $position, int $turnsRunning, int $turnsLimit, string $accountName, array $slots, ?int $ownSlotsUsed, ?int $ownSlotsCap, ?string $stoppableThreadId, ?EvictionReason $reason = null): array
    {
        return [
            'position' => $position,
            'turnsRunning' => $turnsRunning,
            'turnsLimit' => $turnsLimit,
            'accountName' => $accountName,
            'slots' => $slots,
            'ownSlotsUsed' => $ownSlotsUsed,
            'ownSlotsCap' => $ownSlotsCap,
            'stoppableThreadId' => $stoppableThreadId,
            'awakeCap' => (int) config('yak.threads.awake_cap'),
            'idleGraceMinutes' => (int) config('yak.threads.eviction_grace_minutes'),
            // The page knows three reasons; a full automation share reads as a full server.
            'reason' => ($reason === EvictionReason::AutomationShare ? EvictionReason::GlobalCap : $reason)?->value,
        ];
    }

    /**
     * Turns versus time, read from the log row the driver writes when the guard stops a turn.
     *
     * @return 'guard_turns'|'guard_time'|null
     */
    private static function guardKind(Thread $thread): ?string
    {
        $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

        if ($run === null || $run->turn_state !== TurnState::StoppedByGuard) {
            return null;
        }

        $log = TaskLog::query()
            ->where('yak_task_id', $run->yak_task_id)
            ->where('message', 'turn_stopped_by_guard')
            ->where('created_at', '>=', $run->started_at)
            ->latest('id')
            ->first();

        return ($log?->metadata['reason'] ?? null) === RunawayGuard::WALL_CLOCK ? 'guard_time' : 'guard_turns';
    }

    /** 240 becomes "4 hours" and 90 becomes "90 minutes". */
    private static function duration(int $minutes): string
    {
        if ($minutes >= 60 && $minutes % 60 === 0) {
            return Str::plural('hour', intdiv($minutes, 60), true);
        }

        return Str::plural('minute', $minutes, true);
    }

    private static function usageResetsAt(Thread $thread): ?string
    {
        $accountResetsAt = $thread->claudeAccount?->usage_limit_resets_at;

        if ($accountResetsAt !== null) {
            return $accountResetsAt->toIso8601String();
        }

        $stored = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->value('tracker_state');
        $state = is_string($stored) ? json_decode($stored, true) : null;

        $resetsAt = is_array($state) ? ($state['failure']['resetsAt'] ?? $state['rate_limit_resets_at'] ?? null) : null;

        return is_string($resetsAt) ? $resetsAt : null;
    }
}
