<?php

namespace App\Services\Threads;

use App\DataTransferObjects\WipResult;
use App\Enums\RepositoryRole;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Teleport\RepositoryWip;
use App\Services\Teleport\TeleportWorktrees;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\Repos\ThreadRepositoryBranches;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Commits and pushes whatever is in the sandbox workspace to the thread
 * branch, so destroying or evicting the sandbox never loses work. The work of
 * a private thread that its owner has not published is committed and reported as held.
 */
class WipPreserver
{
    private const SUBJECT = 'WIP: Yak sandbox snapshot [skip ci]';

    public function __construct(private SandboxManager $sandboxes, private RepositoryWip $repositoryWip) {}

    /** As long as {@see ThreadSandbox} waits before it tries again. */
    private const FAILURE_SECONDS = 3600;

    private const TELEPORT_SUBJECT = 'WIP: teleport to local machine [skip ci]';

    public function preserve(Thread $thread): WipResult
    {
        return $this->run($thread, $this->message($thread));
    }

    /**
     * Preserves the primary workspace, every Changes extra and the worktrees of moved subagents. Every repository is attempted;
     * the first failure is rethrown afterwards so no push hides another.
     *
     * @return bool True when commits are held back, so this sandbox has the only copy of them.
     */
    public function preserveAll(Thread $thread): bool
    {
        $failure = null;
        $isHeld = false;

        try {
            $isHeld = $this->preserve($thread)->isHeld;
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        foreach ($thread->repositories()->where('role', RepositoryRole::Changes)->get() as $row) {
            try {
                $isHeld = $this->preserveExtra($thread, $row)->isHeld || $isHeld;
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        try {
            $isHeld = app(TeleportWorktrees::class)->save($thread) || $isHeld;
        } catch (Throwable $exception) {
            $failure ??= $exception;
        }

        if ($failure !== null) {
            Cache::put(self::failureKey($thread), SecretRedactor::redact($failure->getMessage()), self::FAILURE_SECONDS);

            throw $failure;
        }

        Cache::forget(self::failureKey($thread));

        return $isHeld;
    }

    /** Why the work of the thread could not be saved, when the last try was less than an hour ago. */
    public static function lastFailure(Thread $thread): ?string
    {
        $failure = Cache::get(self::failureKey($thread));

        return is_string($failure) ? $failure : null;
    }

    private static function failureKey(Thread $thread): string
    {
        return "wip-preserver:failure:{$thread->id}";
    }

    /** A checkout without a branch name has work to keep only once it has commits; they get the name of the thread's branch. */
    private function preserveExtra(Thread $thread, ThreadRepository $row): WipResult
    {
        if (blank($row->branch)) {
            if (! $this->hasLocalCommits($thread, $row->sandbox_path)) {
                return new WipResult(false, false, null);
            }

            if (ThreadPublishGuard::hold($thread)) {
                return new WipResult(false, false, null, isHeld: true);
            }

            $row->forceFill(['branch' => ThreadRepositoryBranches::extraBranchFor($thread)])->save();
        }

        return $this->repositoryWip->preserve($thread, $row);
    }

    /**
     * The same commit and push for a teleport down, always signed with the Yak trailer.
     */
    public function preserveForTeleport(Thread $thread): WipResult
    {
        return $this->run($thread, self::TELEPORT_SUBJECT . "\n\n" . $this->trailer());
    }

    private function run(Thread $thread, string $message): WipResult
    {
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);

        // A thread without a branch has work to keep only once it has commits.
        if (blank($thread->branch)) {
            if ($thread->isWorkspaceOnly() || ! $this->hasLocalCommits($thread)) {
                return new WipResult(false, false, null);
            }

            if (ThreadPublishGuard::hold($thread)) {
                return new WipResult(false, false, null, isHeld: true);
            }

            if (app(EnsurePushedBranch::class)->startBranchIfCommitsAhead($thread) === null) {
                return new WipResult(false, false, null);
            }
        }

        $this->assertNotOnDefaultBranch($thread);

        $isDirty = trim($this->git($thread, ['status', '--porcelain'])->output()) !== '';
        $isAhead = $this->hasLocalCommits($thread);

        if (! $isDirty && ! $isAhead) {
            return new WipResult(false, false, null);
        }

        if ($isDirty) {
            $this->mustGit($thread, ['add', '-A'], 'add');
            $this->mustGit($thread, [...CommitAuthor::gitArguments($thread), 'commit', '-m', $message], 'commit');
        }

        if (! $this->push($thread)) {
            return new WipResult($isDirty, false, null, isHeld: true);
        }

        $sha = trim($this->mustGit($thread, ['rev-parse', 'HEAD'], 'rev-parse')->output());
        $thread->forceFill(['wip_commit_sha' => $sha])->save();

        return new WipResult($isDirty, true, $sha);
    }

    /**
     * A checkout left on the default branch holds the default branch's history, not the thread's work, so pushing its
     * HEAD would put that history on the thread branch. The work stays in the sandbox instead.
     *
     * @throws SandboxCommandFailed
     */
    private function assertNotOnDefaultBranch(Thread $thread): void
    {
        $current = trim($this->git($thread, ['rev-parse', '--abbrev-ref', 'HEAD'])->output());
        $defaultBranch = Repository::query()->where('slug', $thread->repo)->value('default_branch') ?: 'main';

        if ($current === $defaultBranch && $current !== $thread->branch) {
            throw new SandboxCommandFailed("The sandbox is on the default branch '{$current}', not {$thread->branch}. Refusing to push.", 1);
        }
    }

    /**
     * Whether the checkout has commits that no branch on GitHub has. The branches that only keep the work of subagent
     * worktrees do not count: once Claude merged that work, the thread's branch needs it too.
     */
    private function hasLocalCommits(Thread $thread, ?string $path = null): bool
    {
        $kept = array_map(fn (string $branch): string => "--exclude=origin/{$branch}", array_filter(array_column($thread->moved_worktrees ?? [], 'saved_branch')));

        return (int) trim($this->git($thread, [...($path === null ? [] : ['-C', $path]), 'rev-list', '--count', 'HEAD', '--not', ...$kept, '--remotes=origin'])->output()) > 0;
    }

    private function push(Thread $thread): bool
    {
        return app(WipPush::class)->push(
            $thread,
            $thread->repo,
            (string) $thread->branch,
            fn (array $arguments): ProcessResult => $this->git($thread, $arguments),
            fn (string $operation, ProcessResult $result): SandboxCommandFailed => $this->failure($thread, $operation, $result),
            CommitAuthor::gitArguments($thread),
        );
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(Thread $thread, array $arguments): ProcessResult
    {
        return $this->sandboxes->exec($thread, ['git', ...$arguments]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function mustGit(Thread $thread, array $arguments, string $operation): ProcessResult
    {
        $result = $this->git($thread, $arguments);

        if ($result->failed()) {
            throw $this->failure($thread, $operation, $result);
        }

        return $result;
    }

    /** Error text never carries a URL, since remotes can embed credentials. */
    private function failure(Thread $thread, string $operation, ProcessResult $result): SandboxCommandFailed
    {
        $stderr = trim($result->errorOutput());
        $remote = trim($this->git($thread, ['remote', 'get-url', 'origin'])->output());

        if ($remote !== '') {
            $stderr = str_replace($remote, '[remote]', $stderr);
        }

        $stderr = mb_substr((string) preg_replace('#[a-z][a-z0-9+.-]*://\S+#i', '[url]', $stderr), 0, 500);

        return new SandboxCommandFailed("WIP {$operation} failed (exit {$result->exitCode()}): {$stderr}", (int) $result->exitCode());
    }

    private function message(Thread $thread): string
    {
        return CommitAuthor::for($thread) !== null
            ? self::SUBJECT . "\n\n" . $this->trailer()
            : self::SUBJECT;
    }

    private function trailer(): string
    {
        return 'Co-authored-by: Yak <' . config('yak.git_user_email') . '>';
    }
}
