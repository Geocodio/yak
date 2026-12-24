<?php

namespace App\Services\Teleport;

use App\Enums\RepositoryRole;
use App\Exceptions\SandboxCommandFailed;
use App\GitOperations;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\ExistingPullRequest;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\Repos\ThreadRepositoryBranches;
use App\Services\Threads\Secrets\SecretPushGuard;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Log;

/**
 * Guarantees a branch exists on the remote before a teleport down records its head.
 * A fresh Yak branch sits at the default branch head, so nothing else would push it.
 */
class EnsurePushedBranch
{
    public function __construct(private readonly SandboxManager $sandboxes) {}

    /**
     * @throws SandboxCommandFailed With a message that carries no remote URL.
     */
    public function ensure(Thread $thread, string $path, string $branch, ?string $repo = null): void
    {
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);

        if ($this->existsOnRemote($thread, $path, $branch)) {
            return;
        }

        $this->push($thread, $path, $branch, $repo);
    }

    /**
     * pushIfBehind() for the thread's primary repository and its branch.
     *
     * @throws SandboxCommandFailed With a message that carries no remote URL.
     */
    public function pushPrimaryIfBehind(Thread $thread): bool
    {
        $primary = $thread->repositories()->where('role', RepositoryRole::Primary)->first();

        if ($primary === null || $primary->isWorkspace()) {
            return false;
        }

        app(ExistingPullRequest::class)->linkIfBuiltOn($thread, $primary);

        $branch = blank($primary->branch) ? $thread->branch : $primary->branch;

        // A private thread gets no branch before its owner publishes it.
        if (blank($branch) && ThreadPublishGuard::holdsBack($thread)) {
            $this->primaryHasCommitsAhead($thread) && ThreadPublishGuard::hold($thread);

            return false;
        }

        if (blank($branch)) {
            $branch = $this->startBranchForCommits($thread, $primary);
        }

        if (blank($branch)) {
            return false;
        }

        $isPushed = $this->pushIfBehind($thread, $primary->sandbox_path, (string) $branch);

        if (! $isPushed) {
            $this->assertNoCommitsOnAnotherBranch($thread, $primary->sandbox_path, (string) $branch);
        }

        return $isPushed;
    }

    /**
     * Only the thread's own branch is pushed, so commits on another one would stay in the sandbox without a word.
     *
     * @throws SandboxCommandFailed
     */
    private function assertNoCommitsOnAnotherBranch(Thread $thread, string $path, string $branch): void
    {
        $current = trim($this->sandboxes->exec($thread, ['git', '-C', $path, 'rev-parse', '--abbrev-ref', 'HEAD'])->output());

        if ($current === '' || $current === $branch) {
            return;
        }

        $unpushed = $this->sandboxes->exec($thread, ['git', '-C', $path, 'rev-list', '--count', 'HEAD', '--not', '--remotes=origin']);

        if ($unpushed->successful() && (int) trim($unpushed->output()) > 0) {
            throw new SandboxCommandFailed("New commits are on {$current}, but this thread pushes {$branch}.", 1);
        }
    }

    /**
     * Gives a thread that made commits without a branch its `yak/thread-{id}` branch. Called after the publish gate.
     *
     * @throws SandboxCommandFailed When the branch cannot be created in the sandbox.
     */
    public function startBranchIfCommitsAhead(Thread $thread): ?string
    {
        $primary = $thread->repositories()->where('role', RepositoryRole::Primary)->first();

        if ($primary === null || blank($primary->sandbox_path) || $thread->isWorkspaceOnly()) {
            return null;
        }

        return $this->startBranchForCommits($thread, $primary);
    }

    /**
     * Whether the primary repository has commits the default branch lacks.
     */
    public function primaryHasCommitsAhead(Thread $thread): bool
    {
        $primary = $thread->repositories()->where('role', RepositoryRole::Primary)->first();

        if ($primary === null || blank($primary->sandbox_path) || $thread->isWorkspaceOnly()) {
            return false;
        }

        $defaultBranch = Repository::query()->where('slug', $thread->repo)->value('default_branch') ?: 'main';
        $ahead = $this->sandboxes->exec($thread, ['git', '-C', $primary->sandbox_path, 'rev-list', '--count', "origin/{$defaultBranch}..HEAD"]);

        return $ahead->successful() && (int) trim($ahead->output()) > 0;
    }

    /**
     * The other remote branches whose work the checkout of the primary repository builds on: their last commit is part of
     * HEAD and the default branch lacks it.
     *
     * @return list<string>
     */
    public function otherBranchesInPrimary(Thread $thread): array
    {
        $primary = $thread->repositories()->where('role', RepositoryRole::Primary)->first();

        if ($primary === null || blank($primary->sandbox_path) || $thread->isWorkspaceOnly()) {
            return [];
        }

        $defaultBranch = Repository::query()->where('slug', $thread->repo)->value('default_branch') ?: 'main';
        $references = $this->sandboxes->exec($thread, ['git', '-C', $primary->sandbox_path, 'for-each-ref', '--merged=HEAD', "--no-merged=origin/{$defaultBranch}", '--format=%(refname:lstrip=3)', 'refs/remotes/origin']);

        return $references->successful()
            ? array_values(array_diff(array_filter(explode("\n", trim($references->output()))), [$thread->branch, $defaultBranch, 'HEAD']))
            : [];
    }

    /**
     * A thread that made commits without ever naming a branch (a research thread that grew changes) gets `yak/thread-{id}`
     * on the thread, its primary row, the task that owns the pull request and its extra repositories.
     *
     * @throws SandboxCommandFailed When the branch cannot be created in the sandbox.
     */
    private function startBranchForCommits(Thread $thread, ThreadRepository $primary): ?string
    {
        if (! $this->primaryHasCommitsAhead($thread)) {
            return null;
        }

        $branch = ThreadRepositoryBranches::nameFor($thread);
        $checkout = $this->sandboxes->exec($thread, ['git', '-C', $primary->sandbox_path, 'checkout', '-B', $branch]);

        if ($checkout->failed()) {
            throw new SandboxCommandFailed('Could not create the branch ' . $branch . ': ' . mb_substr(trim($checkout->errorOutput()), 0, 300), (int) $checkout->exitCode());
        }

        $thread->forceFill(['branch' => $branch])->save();
        $primary->forceFill(['branch' => $branch])->save();
        $thread->pullRequestTask()?->forceFill(['branch_name' => $branch])->save();
        app(ThreadRepositoryBranches::class)->assign($thread);

        return $branch;
    }

    /**
     * Pushes the checked-out branch when its commits are not on the remote yet: a branch the remote lacks, or one
     * behind HEAD. Only a fast-forward goes out, so work a person pushed to the branch is never overwritten.
     *
     * @return bool Whether a push happened.
     *
     * @throws SandboxCommandFailed When GitHub cannot be reached or refuses the push, with a message that carries no remote URL.
     */
    public function pushIfBehind(Thread $thread, string $path, string $branch): bool
    {
        $current = trim($this->sandboxes->exec($thread, ['git', '-C', $path, 'rev-parse', '--abbrev-ref', 'HEAD'])->output());
        $head = trim($this->sandboxes->exec($thread, ['git', '-C', $path, 'rev-parse', 'HEAD'])->output());

        if ($current !== $branch || $head === '') {
            return false;
        }

        $repository = Repository::query()->where('slug', $thread->repo)->first();
        $defaultBranches = filled($repository?->default_branch) ? [$repository->default_branch] : ['main', 'master'];

        if (in_array($branch, $defaultBranches, true)) {
            Log::channel('yak')->warning('Refused to push the default branch of a thread', ['thread_id' => $thread->id, 'branch' => $branch]);

            return false;
        }

        app(ThreadGitHubCredentials::class)->ensureFresh($thread);

        $remote = $this->lookUpRemote($thread, $path, $branch);

        if (! $this->hasAnswered($remote) && ! GitOperations::isNetworkError($remote->errorOutput())) {
            // The sandbox may have lost its GitHub login while Yak still counts it as fresh.
            app(ThreadGitHubCredentials::class)->expire($thread);
            app(ThreadGitHubCredentials::class)->ensureFresh($thread);
            $remote = $this->lookUpRemote($thread, $path, $branch);
        }

        if (! $this->hasAnswered($remote)) {
            throw new SandboxCommandFailed("Could not reach GitHub (exit {$remote->exitCode()}): {$this->errorWithoutUrl($thread, $path, $remote)}", (int) $remote->exitCode());
        }

        $remoteHead = $remote->exitCode() === 0 ? (string) strtok(trim($remote->output()), "\t ") : '';

        if ($remoteHead === $head) {
            $this->isContainedInDefaultBranch($thread, $path, $defaultBranches) || $this->recordPushed($thread, $head);

            return false;
        }

        if ($remoteHead === '' && $this->isContainedInDefaultBranch($thread, $path, $defaultBranches)) {
            return false;
        }

        $isFastForward = $remoteHead === '' || $this->sandboxes->exec($thread, ['git', '-C', $path, 'merge-base', '--is-ancestor', $remoteHead, 'HEAD'])->successful();

        if (! $isFastForward) {
            return false;
        }

        if (! $this->push($thread, $path, $branch)) {
            return false;
        }

        $this->recordPushed($thread, $head);

        return true;
    }

    /**
     * Keeps the commit that GitHub has on the primary row, whoever pushed it: Yak now, or Claude during the turn.
     */
    private function recordPushed(Thread $thread, string $sha): void
    {
        $thread->repositories()->where('role', RepositoryRole::Primary)->first()?->recordPush($thread, $sha);
    }

    /**
     * Whether HEAD adds nothing to the default branch, so pushing it would only create an empty branch on the remote
     * (and start CI for it). A missing ref or any other git failure counts as not contained.
     *
     * @param  list<string>  $defaultBranches
     */
    private function isContainedInDefaultBranch(Thread $thread, string $path, array $defaultBranches): bool
    {
        foreach ($defaultBranches as $defaultBranch) {
            if ($this->sandboxes->exec($thread, ['git', '-C', $path, 'merge-base', '--is-ancestor', 'HEAD', "origin/{$defaultBranch}"])->successful()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return bool False when the private thread holds the push back.
     *
     * @throws SandboxCommandFailed With a message that carries no remote URL.
     */
    private function push(Thread $thread, string $path, string $branch, ?string $repo = null): bool
    {
        return ThreadPublishGuard::publish($thread, fn () => $this->pushNow($thread, $path, $branch), $repo);
    }

    private function pushNow(Thread $thread, string $path, string $branch): void
    {
        $git = fn (array $arguments): ProcessResult => $this->sandboxes->exec($thread, array_values(['git', '-C', $path, ...$arguments]));
        $push = app(SecretPushGuard::class)->refusal($thread, $git) ?? $git(['push', 'origin', "HEAD:refs/heads/{$branch}"]);

        if ($push->failed()) {
            app(ThreadGitHubCredentials::class)->expire($thread);

            throw new SandboxCommandFailed("WIP push failed (exit {$push->exitCode()}): {$this->errorWithoutUrl($thread, $path, $push)}", (int) $push->exitCode());
        }
    }

    private function lookUpRemote(Thread $thread, string $path, string $branch): ProcessResult
    {
        return $this->sandboxes->exec($thread, ['git', '-C', $path, 'ls-remote', '--exit-code', '--heads', 'origin', $branch]);
    }

    /** Exit 0 means the remote has the branch and exit 2 that it lacks it; with anything else the remote said nothing. */
    private function hasAnswered(ProcessResult $lookup): bool
    {
        return in_array($lookup->exitCode(), [0, 2], true);
    }

    private function errorWithoutUrl(Thread $thread, string $path, ProcessResult $failed): string
    {
        $stderr = trim($failed->errorOutput());
        $remote = trim($this->sandboxes->exec($thread, ['git', '-C', $path, 'remote', 'get-url', 'origin'])->output());

        if ($remote !== '') {
            $stderr = str_replace($remote, '[remote]', $stderr);
        }

        return mb_substr((string) preg_replace('#[a-z][a-z0-9+.-]*://\S+#i', '[url]', $stderr), 0, 500);
    }

    /**
     * Exit 2 means the remote answered and the branch is absent; any other failure is not taken as absent.
     */
    public function existsOnRemote(Thread $thread, string $path, string $branch): bool
    {
        return $this->lookUpRemote($thread, $path, $branch)->exitCode() !== 2;
    }
}
