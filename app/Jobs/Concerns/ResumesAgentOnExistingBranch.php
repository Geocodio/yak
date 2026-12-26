<?php

namespace App\Jobs\Concerns;

use App\Channels\GitHub\PullRequestAuthor;
use App\Contracts\SandboxShell;
use App\Exceptions\ExternalBranchPushException;
use App\GitOperations;
use App\Models\Repository;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Secrets\SecretPushGuard;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Facades\Log;

trait ResumesAgentOnExistingBranch
{
    /**
     * A task sandbox gets its git identity and credential helper here. A
     * thread sandbox has both from its restore and the after-turn job.
     */
    private function configureGitAccess(SandboxShell $sandbox, string $containerName, Repository $repository, bool $withIdentity = false): void
    {
        if (! $sandbox instanceof IncusSandboxManager) {
            return;
        }

        if ($withIdentity) {
            $sandbox->configureGitIdentity($containerName, CommitAuthor::ofUser(PullRequestAuthor::forTask($this->task)));
        }

        $sandbox->injectGitCredentials($containerName, $repository);
    }

    /**
     * Configure git, refresh the default branch, then check out the task
     * branch, creating it from the default branch when it was never pushed.
     */
    protected function prepareExistingBranch(
        SandboxShell $sandbox,
        string $containerName,
        Repository $repository,
        string $branchName,
    ): void {
        $workspacePath = IncusSandboxManager::workspacePath();

        $this->configureGitAccess($sandbox, $containerName, $repository, withIdentity: true);

        GitOperations::runRetryingNetworkErrors($sandbox, $containerName, "cd {$workspacePath} && git fetch origin {$repository->default_branch}", 300);
        $escapedBranch = escapeshellarg($branchName);
        $lookup = GitOperations::runRetryingNetworkErrors($sandbox, $containerName, "cd {$workspacePath} && git ls-remote --exit-code --heads origin {$escapedBranch}", 30);

        // Exit 2 means the remote has no such branch: a run that stopped to ask questions never pushed it.
        if ($lookup->exitCode() === 2) {
            $checkout = "git checkout -b {$branchName} origin/{$repository->default_branch}";
        } elseif ($lookup->exitCode() === 0) {
            GitOperations::runRetryingNetworkErrors($sandbox, $containerName, "cd {$workspacePath} && git fetch origin {$branchName}", 300);
            $checkout = "git checkout {$branchName}";
        } else {
            throw new \RuntimeException("Could not check whether branch '{$branchName}' exists on the remote: {$lookup->errorOutput()}");
        }

        $sandbox->run($containerName, "cd {$workspacePath} && {$checkout}", timeout: 300);
    }

    /**
     * Puts the working tree on the pushed head of a branch that existed before the thread. Such a branch is never
     * created here: when it is gone, its work is gone too, and the run says so.
     */
    private function checkOutExistingWork(SandboxShell $sandbox, Repository $repository, string $branchName): void
    {
        $workspacePath = IncusSandboxManager::workspacePath();
        $escapedBranch = escapeshellarg($branchName);

        $this->configureGitAccess($sandbox, '', $repository, withIdentity: true);

        GitOperations::runRetryingNetworkErrors($sandbox, '', "cd {$workspacePath} && git fetch origin {$repository->default_branch}", 300);

        if (GitOperations::runRetryingNetworkErrors($sandbox, '', "cd {$workspacePath} && git ls-remote --exit-code --heads origin {$escapedBranch}", 30)->exitCode() === 2) {
            throw new \RuntimeException("The branch {$branchName} is no longer on GitHub, so Yak cannot continue it.");
        }

        foreach (["git fetch origin {$escapedBranch}" => 300, "git checkout -B {$escapedBranch} " . escapeshellarg("origin/{$branchName}") => 300] as $command => $timeout) {
            $result = GitOperations::runRetryingNetworkErrors($sandbox, '', "cd {$workspacePath} && {$command}", $timeout);

            if ($result->exitCode() !== 0) {
                throw new \RuntimeException("Could not check out the branch {$branchName}: " . trim($result->errorOutput()));
            }
        }
    }

    /**
     * Refuse-to-push-on-default-branch safety check, refresh the credential
     * helper (the token may have expired during a long run), then force-push
     * with lease. A branch that existed before the thread is never forced.
     */
    protected function pushExistingBranch(
        SandboxShell $sandbox,
        string $containerName,
        Repository $repository,
        string $branchName,
    ): void {
        if ($this->task->buildsOnExistingBranch()) {
            $this->pushOntoExternalBranch($sandbox, $containerName, $repository, $branchName);

            return;
        }

        $workspacePath = IncusSandboxManager::workspacePath();

        $branchResult = $sandbox->run($containerName, "cd {$workspacePath} && git rev-parse --abbrev-ref HEAD", timeout: 10);
        $currentBranch = trim($branchResult->output());

        if ($currentBranch === $repository->default_branch) {
            throw new \RuntimeException("Sandbox is on the default branch '{$currentBranch}'. Refusing to push.");
        }

        $this->configureGitAccess($sandbox, $containerName, $repository);

        ThreadPublishGuard::publish($this->task->thread, function () use ($sandbox, $containerName, $workspacePath, $branchName): void {
            $pushResult = app(SecretPushGuard::class)->refusalInShell($this->task->thread, $sandbox, $containerName, $workspacePath, $branchName)
                ?? $sandbox->run($containerName, "cd {$workspacePath} && git push --force-with-lease origin {$branchName}", timeout: 300);

            if ($pushResult->exitCode() !== 0) {
                throw new \RuntimeException("Git push failed in sandbox: {$pushResult->errorOutput()}");
            }
        });
    }

    /**
     * Push new commits onto a branch a person owns. Uncommitted changes to
     * tracked files are discarded (only commits are pushed). Untracked files
     * stay: they are never pushed, and the preview's web server can leave
     * some the sandbox user cannot delete. Their pushes during the run are
     * rebased under Yak's commits, never overwritten: a conflict aborts the
     * rebase and a rejected push fails, and neither ever forces.
     *
     * @throws ExternalBranchPushException
     */
    protected function pushOntoExternalBranch(
        SandboxShell $sandbox,
        string $containerName,
        Repository $repository,
        string $branchName,
    ): void {
        $workspacePath = IncusSandboxManager::workspacePath();
        $escapedBranch = escapeshellarg($branchName);
        $cannotUpdate = new ExternalBranchPushException("I couldn't update the branch `{$branchName}` before pushing.");

        $currentBranch = trim($sandbox->run($containerName, "cd {$workspacePath} && git rev-parse --abbrev-ref HEAD", timeout: 10)->output());

        if ($currentBranch === $repository->default_branch) {
            throw new \RuntimeException("Sandbox is on the default branch '{$currentBranch}'. Refusing to push.");
        }

        $this->configureGitAccess($sandbox, $containerName, $repository);

        $runOrFail = function (string $command, int $timeout) use ($sandbox, $containerName, $workspacePath, $branchName, $cannotUpdate): void {
            $result = $sandbox->run($containerName, "cd {$workspacePath} && {$command}", timeout: $timeout);

            if ($result->exitCode() !== 0) {
                Log::warning('Could not update an external branch before pushing', [
                    'branch' => $branchName,
                    'command' => $command,
                    'error' => trim($result->errorOutput() ?: $result->output()),
                ]);

                throw $cannotUpdate;
            }
        };

        $runOrFail('git reset --hard HEAD', 60);
        $runOrFail("git fetch origin {$escapedBranch}", 60);

        $remoteRef = escapeshellarg("origin/{$branchName}");
        $ancestor = $sandbox->run($containerName, "cd {$workspacePath} && git merge-base --is-ancestor {$remoteRef} HEAD", timeout: 30);
        $ancestorExitCode = $ancestor->exitCode();

        // Exit 1 means the remote has commits HEAD lacks; any other failure is a git error.
        if ($ancestorExitCode > 1) {
            Log::warning('Could not update an external branch before pushing', [
                'branch' => $branchName,
                'command' => 'git merge-base --is-ancestor',
                'error' => trim($ancestor->errorOutput()),
            ]);

            throw $cannotUpdate;
        }

        $branchMoved = $ancestorExitCode === 1;

        if ($branchMoved) {
            $rebase = $sandbox->run($containerName, "cd {$workspacePath} && git rebase {$remoteRef}", timeout: 120);

            if ($rebase->exitCode() !== 0) {
                $sandbox->run($containerName, "cd {$workspacePath} && git rebase --abort", timeout: 30);

                throw new ExternalBranchPushException("The branch `{$branchName}` changed while I was working, and my commits no longer apply cleanly.");
            }
        }

        $isPublished = ThreadPublishGuard::publish($this->task->thread, function () use ($sandbox, $containerName, $workspacePath, $branchName): void {
            // The message goes to the pull request, so it leaves out what the check printed.
            if (app(SecretPushGuard::class)->refusalInShell($this->task->thread, $sandbox, $containerName, $workspacePath) !== null) {
                throw new ExternalBranchPushException('I did not push my commits, because one of them may hold a key that a person shared with this thread.');
            }

            $push = $sandbox->run($containerName, "cd {$workspacePath} && git push origin " . escapeshellarg("HEAD:{$branchName}"), timeout: 300);

            if ($push->exitCode() !== 0) {
                throw new ExternalBranchPushException("GitHub rejected the push to `{$branchName}`. The branch may have changed or be protected.");
            }
        });

        if (! $isPublished) {
            throw new ExternalBranchPushException("This thread is private, and its owner has not agreed to publish its changes to `{$branchName}`.");
        }
    }
}
