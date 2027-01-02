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
    /** {@see lastFailure()} for work that strict mode found and no push would save. */
    public const string WITHOUT_BRANCH = 'There are changed files that are not on a branch.';

    /** {@see lastFailure()} for work in another repository that may be public, so Yak does not push it. */
    public const string NOT_FOR_PUBLIC = 'There is work for another repository that is public.';

    /** {@see lastFailure()} for the files of the Claude session, which {@see ThreadSandbox} saves. */
    public const string CONVERSATION_NOT_SAVED = 'The conversation could not be saved.';

    /** {@see lastFailure()} for an error whose own text can hold a command with its values. */
    private const string UNEXPECTED = 'an unexpected error stopped it';

    /** A minute more than {@see ThreadSandbox} waits before it tries again, so that the wait is over when this ends. */
    private const int FAILURE_SECONDS = 3660;

    private const SUBJECT = 'WIP: Yak sandbox snapshot [skip ci]';

    private const TELEPORT_SUBJECT = 'WIP: teleport to local machine [skip ci]';

    public function __construct(private SandboxManager $sandboxes, private RepositoryWip $repositoryWip) {}

    public function preserve(Thread $thread): WipResult
    {
        return $this->run($thread, $this->message($thread));
    }

    /**
     * Preserves the primary workspace, every Changes extra and the worktrees of moved subagents. Every repository is attempted;
     * the first failure is rethrown afterwards so no push hides another.
     *
     * @param  bool  $isStrict  Files that no push would save are a failure too: changed files of a checkout without a branch, and everything in a thread without a repository.
     * @return bool True when commits are held back, so this sandbox has the only copy of them.
     */
    public function preserveAll(Thread $thread, bool $isStrict = false): bool
    {
        $failure = null;
        $failedRows = [];
        $isHeld = false;

        try {
            $isHeld = $this->run($thread, $this->message($thread), $isStrict)->isHeld;
        } catch (Throwable $exception) {
            $failure = $exception;
            $failedRows[] = (int) $thread->repositories()->where('role', RepositoryRole::Primary)->value('id');
        }

        foreach ($thread->repositories()->where('role', RepositoryRole::Changes)->get() as $row) {
            try {
                $isHeld = $this->preserveExtra($thread, $row, $isStrict)->isHeld || $isHeld;
            } catch (Throwable $exception) {
                $failure ??= $exception;
                $failedRows[] = $row->id;
            }
        }

        try {
            $isHeld = app(TeleportWorktrees::class)->save($thread) || $isHeld;
        } catch (Throwable $exception) {
            $failure ??= $exception;
            // No row knows what was pushed of a worktree.
            $failedRows[] = 0;
        }

        if ($failure !== null) {
            $this->rememberFailure($thread, $failure instanceof SandboxCommandFailed ? SecretRedactor::redact($failure->getMessage()) : self::UNEXPECTED, $failedRows);

            throw $failure;
        }

        // The page of the thread explains the other two reasons to hold work back.
        if ($isHeld && ! ThreadPublishGuard::hasHeldWork($thread) && ! $thread->lostPrivateAccess()) {
            $this->rememberFailure($thread, self::NOT_FOR_PUBLIC, [0]);
        } else {
            $this->forgetFailure($thread);
        }

        return $isHeld;
    }

    public function rememberUnsavedConversation(Thread $thread): void
    {
        $this->rememberFailure($thread, self::CONVERSATION_NOT_SAVED, [0]);
    }

    public function forgetFailure(Thread $thread): void
    {
        Cache::forget(self::failureKey($thread));
    }

    /** @param  list<int>  $failedRows  the repositories of the thread that failed, 0 for what no row stands for */
    private function rememberFailure(Thread $thread, string $text, array $failedRows): void
    {
        Cache::put(self::failureKey($thread), ['text' => $text, 'pushed' => self::pushedCommits($thread, $failedRows)], self::FAILURE_SECONDS);
    }

    /** Why the work of the thread could not be saved, when the last try was about an hour ago or less. */
    public static function lastFailure(Thread $thread): ?string
    {
        return self::remembered($thread)['text'] ?? null;
    }

    /** Whether every repository of the last failure got a new commit on GitHub since, as after a later turn. */
    public static function isPushedSinceFailure(Thread $thread): bool
    {
        $pushed = self::remembered($thread)['pushed'] ?? [];
        $now = self::pushedCommits($thread, array_keys($pushed));

        return $pushed !== [] && array_all($pushed, fn (?string $commit, int $row): bool => $now[$row] !== $commit);
    }

    /** @return array{text: string, pushed: array<int, string|null>}|null */
    private static function remembered(Thread $thread): ?array
    {
        return Cache::get(self::failureKey($thread));
    }

    /**
     * @param  list<int>  $rows
     * @return array<int, string|null>
     */
    private static function pushedCommits(Thread $thread, array $rows): array
    {
        return $thread->repositories()->whereKey($rows)->pluck('last_pushed_sha', 'id')->all() + array_fill_keys($rows, null);
    }

    private static function failureKey(Thread $thread): string
    {
        return "wip-preserver:failure:{$thread->id}";
    }

    /** A checkout without a branch name has work to keep only once it has commits; they get the name of the thread's branch. */
    private function preserveExtra(Thread $thread, ThreadRepository $row, bool $isStrict): WipResult
    {
        if (blank($row->branch)) {
            if ($this->repositoryWip->isMissing($thread, $row)) {
                return new WipResult(false, false, null);
            }

            if (! $this->repositoryWip->hasLocalCommits($thread, $row, $this->worktreeBranches($thread))) {
                if ($isStrict && $this->repositoryWip->isDirty($thread, $row)) {
                    throw new SandboxCommandFailed(self::WITHOUT_BRANCH, 1);
                }

                return new WipResult(false, false, null);
            }

            if (ThreadPublishGuard::hold($thread)) {
                return new WipResult(false, false, null, isHeld: true);
            }

            $row->forceFill(['branch' => ThreadRepositoryBranches::extraBranchFor($thread)])->save();
        }

        return $this->repositoryWip->preserve($thread, $row, self::SUBJECT);
    }

    /**
     * The same commit and push for a teleport down, always signed with the Yak trailer.
     */
    public function preserveForTeleport(Thread $thread): WipResult
    {
        return $this->run($thread, self::TELEPORT_SUBJECT . "\n\n" . $this->trailer());
    }

    private function run(Thread $thread, string $message, bool $isStrict = false): WipResult
    {
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);

        // A thread without a branch has work to keep only once it has commits.
        if (blank($thread->branch)) {
            if ($thread->isWorkspaceOnly() || ! $this->hasLocalCommits($thread)) {
                if ($isStrict && ($this->isDirty($thread) || ($thread->isWorkspaceOnly() && $this->hasLocalCommits($thread)))) {
                    throw new SandboxCommandFailed(self::WITHOUT_BRANCH, 1);
                }

                return new WipResult(false, false, null);
            }

            if (ThreadPublishGuard::hold($thread)) {
                return new WipResult(false, false, null, isHeld: true);
            }

            if (app(EnsurePushedBranch::class)->startBranchIfCommitsAhead($thread) === null) {
                throw new SandboxCommandFailed('The commits in the sandbox could not be put on a branch.', 1);
            }
        }

        $this->assertNotOnDefaultBranch($thread);

        $isDirty = $this->isDirty($thread);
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
        $head = $this->git($thread, ['rev-parse', '--abbrev-ref', 'HEAD']);

        if ($head->failed() && ! WipPush::isWithoutCommits(fn (array $arguments): ProcessResult => $this->git($thread, $arguments))) {
            throw $this->failure($thread, 'rev-parse', $head);
        }

        $current = trim($head->output());
        $defaultBranch = Repository::query()->where('slug', $thread->repo)->value('default_branch') ?: 'main';

        if ($current === $defaultBranch && $current !== $thread->branch) {
            throw new SandboxCommandFailed("The sandbox is on the default branch '{$current}', not {$thread->branch}. Refusing to push.", 1);
        }
    }

    private function isDirty(Thread $thread): bool
    {
        return trim($this->mustGit($thread, ['status', '--porcelain'], 'status')->output()) !== '';
    }

    private function hasLocalCommits(Thread $thread): bool
    {
        return WipPush::hasLocalCommits(
            fn (array $arguments): ProcessResult => $this->git($thread, $arguments),
            fn (string $operation, ProcessResult $result): SandboxCommandFailed => $this->failure($thread, $operation, $result),
            $this->worktreeBranches($thread),
        );
    }

    /**
     * The branches that only keep the work of subagent worktrees. Once Claude merged that work, the thread's branch needs
     * it too.
     *
     * @return list<string>
     */
    private function worktreeBranches(Thread $thread): array
    {
        return array_values(array_filter(array_column($thread->moved_worktrees ?? [], 'saved_branch')));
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
