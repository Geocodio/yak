<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryRole;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadDiffData;
use App\Http\Resources\ThreadPageData;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\PublishHeldWorkJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Devices\ShortLockWait;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Whether Open PR applies to a thread for a person, and opening it once.
 */
final class OpenPullRequest
{
    public function __construct(private readonly ThreadAccess $access, private readonly PullRequestOpening $opening, private readonly HeldWork $heldWork) {}

    /**
     * GitHub refuses a pull request for a branch it has not got, so commits still only in the sandbox go out first.
     * A sandbox that cannot be woken is skipped: its branch was pushed by the turns that made it, or the PR job reports it.
     *
     * @throws ThreadActionRefused
     */
    private function pushBranchIfBehind(Thread $thread): void
    {
        try {
            if (! app(ThreadSandbox::class)->ensureAwake($thread)->ready) {
                return;
            }

            app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread);
        } catch (SandboxCommandFailed $failure) {
            report($failure);

            throw ThreadActionRefused::because(ThreadActionRefused::SANDBOX_UNAVAILABLE, 'Yak could not push the branch to GitHub. Try again in a moment.');
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * True for a driver on an open thread that has pull-request-bound changes, no pull request and no opening running or held.
     */
    public function canOpen(Thread $thread, User $viewer): bool
    {
        if (! $this->access->canPublish($viewer, $thread) || ! $thread->isOpen() || ThreadPageData::pullRequest($thread) !== null) {
            return false;
        }

        $state = $this->opening->stateFor($thread)['state'] ?? null;

        return ($state === null || $state === 'failed') && (ThreadDiffData::totals($thread)['pullRequestFilesCount'] ?? 0) > 0;
    }

    /**
     * Opens the pull request for the thread's latest branch once: a repeat while it opens, after it opened or while a
     * co-owner holds it starts nothing. The opening is claimed on the thread row, so a cache flush never lets a
     * second job through. On the main thread of a private family one confirmation covers everybody: the commits that its
     * sub-threads kept in their sandboxes are pushed and get their pull requests as well.
     *
     * @return 'opening'|'open'|'held'
     *
     * @throws ThreadActionRefused
     */
    public function open(Thread $thread, User $user, bool $acknowledgedPrivatePublish): string
    {
        $this->assertMayPublish($thread, $user);
        $published = $this->publishHeldWork($thread, $acknowledgedPrivatePublish);
        $isPublishing = $published->isNotEmpty();

        if (ThreadPageData::pullRequest($thread) !== null) {
            return $isPublishing ? 'opening' : 'open';
        }

        if (($this->opening->stateFor($thread)['state'] ?? null) === 'held') {
            return 'held';
        }

        ThreadPublishGuard::assertAcknowledged($thread, $acknowledgedPrivatePublish);

        // Threads started from the dashboard or by teleport keep their branch on the thread, not on the task.
        $task = $thread->pullRequestTask();
        $branch = $task->branch_name ?? $thread->branch;

        $changesOnlyExtras = $this->changesOnlyExtras($thread);

        if (blank($branch) && ! $changesOnlyExtras) {
            $branch = $this->startBranchAfterGate($thread);
        }

        // A main thread that only planned has a branch name and nothing on it, so its click is for the sub-threads alone.
        $hasOwnWork = $published->contains($thread) || (ThreadDiffData::totals($thread)['pullRequestFilesCount'] ?? 0) > 0;

        if ($isPublishing && ($task === null || blank($branch) || ! $hasOwnWork)) {
            return 'opening';
        }

        if ($task === null || (blank($branch) && ! $changesOnlyExtras)) {
            throw ThreadActionRefused::because(ThreadActionRefused::NOTHING_TO_PUBLISH, 'This thread has no changes to publish yet.');
        }

        // The agreement is for this work: a click that finds nothing to publish leaves the thread closed.
        ThreadPublishGuard::acknowledge($thread);

        return $changesOnlyExtras ? $this->startExtras($thread) : $this->start($thread, $task, (string) $branch);
    }

    /**
     * Whether the last diff has nothing for the primary repository, so GitHub has no branch to open its pull request from.
     */
    private function changesOnlyExtras(Thread $thread): bool
    {
        return $thread->diff()->value('files_count') === 0
            && $thread->repositories()->where('role', RepositoryRole::Changes)->exists();
    }

    /**
     * `open` or `held` when {@see open()} would start nothing: a pull request exists, or a co-owner holds the change.
     * Null when opening needs the job. Reads only the database.
     *
     * @return 'open'|'held'|null
     */
    public function settledState(Thread $thread): ?string
    {
        if ($this->heldWork->waitingFor($thread)->isNotEmpty()) {
            return null;
        }

        if (ThreadPageData::pullRequest($thread) !== null) {
            return 'open';
        }

        return ($this->opening->stateFor($thread)['state'] ?? null) === 'held' ? 'held' : null;
    }

    /**
     * The refusals of {@see open()} that need no sandbox, GitHub or write: who may publish and the private-publish
     * acknowledgement. A request answers them before it queues the job that wakes the sandbox and opens the pull request.
     *
     * @throws ThreadActionRefused
     * @throws ValidationException
     */
    public function refuseBeforeQueueing(Thread $thread, User $user, bool $acknowledgedPrivatePublish): void
    {
        $this->assertMayPublish($thread, $user);

        if ($this->heldWork->waitingFor($thread)->isNotEmpty()) {
            ThreadPublishGuard::assertAcknowledged($thread, $acknowledgedPrivatePublish);

            return;
        }

        if (ThreadPageData::pullRequest($thread) !== null || ($this->opening->stateFor($thread)['state'] ?? null) === 'held') {
            return;
        }

        ThreadPublishGuard::assertAcknowledged($thread, $acknowledgedPrivatePublish);

        $task = $thread->pullRequestTask();

        if ($task === null || (blank($task->branch_name ?? $thread->branch) && ! $thread->hasRepository() && ! $this->changesOnlyExtras($thread))) {
            throw ThreadActionRefused::because(ThreadActionRefused::NOTHING_TO_PUBLISH, 'This thread has no changes to publish yet.');
        }
    }

    /**
     * @throws ThreadActionRefused
     */
    public function assertMayPublish(Thread $thread, User $user): void
    {
        if (! $this->access->canPublish($user, $thread)) {
            throw ThreadActionRefused::because(ThreadActionRefused::OWNER_PUBLISHES, ThreadPublishGuard::onlyOwnerCan($thread, 'publish it to GitHub'));
        }
    }

    /**
     * Records the confirmation and publishes every thread of the family that waited for it.
     *
     * @return Collection<int, Thread> those threads
     */
    private function publishHeldWork(Thread $thread, bool $acknowledgedPrivatePublish): Collection
    {
        $waiting = $this->heldWork->waitingFor($thread);

        if ($waiting->isEmpty()) {
            return $waiting;
        }

        ThreadPublishGuard::assertAcknowledged($thread, $acknowledgedPrivatePublish);
        ThreadPublishGuard::acknowledge($thread);

        foreach ($waiting as $held) {
            PublishHeldWorkJob::dispatch($held->id);
        }

        return $waiting;
    }

    /**
     * Opens the pull request that openAfterTurn left for a failed push, once a later push has worked.
     */
    public function openAfterRecoveredPush(Thread $thread): void
    {
        if ($thread->unpushed_commits_error === null && Cache::pull(self::waitsForPushKey($thread)) === true) {
            $this->openAfterTurn($thread);
        }
    }

    private static function waitsForPushKey(Thread $thread): string
    {
        return "open-pull-request:waits-for-push:{$thread->id}";
    }

    /**
     * After a turn that left commits ahead of the default branch on a thread that had none (a research thread that grew
     * changes), the pull request opens through the same path as the button. A private thread waits for its owner's click;
     * a click on the main thread counts for its sub-threads as well.
     */
    public function openAfterTurn(Thread $thread): void
    {
        if (ThreadPublishGuard::waitsForOwner($thread) || $thread->isWorkspaceOnly() || blank($thread->branch)) {
            return;
        }

        if ($thread->unpushed_commits_error !== null) {
            Cache::put(self::waitsForPushKey($thread), true, now()->addDays(2));

            return;
        }

        $task = $thread->pullRequestTask();

        if ($task === null || $task->pr_url !== null || ThreadPageData::pullRequest($thread) !== null || ($this->opening->stateFor($thread)['state'] ?? null) !== null) {
            return;
        }

        if (! app(EnsurePushedBranch::class)->primaryHasCommitsAhead($thread)) {
            return;
        }

        if ($this->continuesOpenPullRequest($thread)) {
            return;
        }

        $this->start($thread, $task, (string) $thread->branch);
    }

    /**
     * Whether the commits of a main thread sit on top of another branch that has an open pull request. A second pull request
     * would repeat that work, so a person decides. A sub-thread starts from the branch of its main thread on purpose.
     */
    private function continuesOpenPullRequest(Thread $thread): bool
    {
        if ($thread->isChild()) {
            return false;
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        foreach (app(EnsurePushedBranch::class)->otherBranchesInPrimary($thread) as $branch) {
            $pullRequest = app(AppService::class)->findOpenPullRequestForBranch($installationId, Repository::githubNameFor((string) $thread->repo), $branch);

            if ($pullRequest !== null) {
                Log::channel('yak')->info('Opened no pull request: the commits continue another one', ['thread_id' => $thread->id, 'branch' => $branch, 'pull_request' => $pullRequest['number'] ?? null]);

                return true;
            }
        }

        return false;
    }

    /**
     * A thread with commits and no branch gets its branch only now: the click of the owner confirms the publish.
     *
     * @throws ThreadActionRefused
     */
    private function startBranchAfterGate(Thread $thread): ?string
    {
        try {
            if (! app(ThreadSandbox::class)->ensureAwake($thread)->ready) {
                return null;
            }

            $branch = app(EnsurePushedBranch::class)->startBranchIfCommitsAhead($thread);
        } catch (SandboxCommandFailed $failure) {
            report($failure);

            throw ThreadActionRefused::because(ThreadActionRefused::SANDBOX_UNAVAILABLE, 'Yak could not create the branch. Try again in a moment.');
        }

        if ($branch !== null && $thread->unpushed_commits_error !== null) {
            $thread->forceFill(['unpushed_commits_error' => null, 'unpushed_commits_attempts' => 0, 'unpushed_commits_at' => null])->save();
        }

        return $branch;
    }

    /**
     * Pushes the changed extra repositories and opens their pull requests. The primary gets none.
     *
     * @return 'opening'
     *
     * @throws ThreadActionRefused
     */
    private function startExtras(Thread $thread): string
    {
        $claimedAt = now()->startOfSecond();

        if (! $this->opening->claim($thread, $claimedAt)) {
            return 'opening';
        }

        try {
            if (app(ThreadSandbox::class)->ensureAwake($thread)->ready) {
                app(UnpushedCommits::class)->push($thread);
            }

            if (app(ThreadRepositoryPullRequests::class)->openRequested($thread)) {
                return 'opening';
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->opening->release($thread, $claimedAt);

            throw new HttpException(503, 'Yak could not start the pull request. Try again in a moment.');
        }

        $this->opening->release($thread, $claimedAt);

        throw $thread->unpushed_commits_error === null
            ? ThreadActionRefused::because(ThreadActionRefused::NOTHING_TO_PUBLISH, 'This thread has no changes to publish yet.')
            : ThreadActionRefused::because(ThreadActionRefused::SANDBOX_UNAVAILABLE, 'Yak could not push the branch to GitHub. Try again in a moment.');
    }

    /**
     * @return 'opening'
     */
    private function start(Thread $thread, YakTask $task, string $branch): string
    {
        if ($task->branch_name === null) {
            ShortLockWait::threadTransaction(fn () => $task->update(['branch_name' => $branch]));
        }

        $this->pushBranchIfBehind($thread);

        $claimedAt = now()->startOfSecond();

        if ($this->opening->claim($thread, $claimedAt)) {
            try {
                CreatePullRequestJob::dispatch($task);
            } catch (Throwable $exception) {
                report($exception);
                $this->opening->release($thread, $claimedAt);

                throw new HttpException(503, 'Yak could not start the pull request. Try again in a moment.');
            }
        }

        return 'opening';
    }
}
