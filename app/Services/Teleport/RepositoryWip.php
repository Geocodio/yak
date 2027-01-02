<?php

namespace App\Services\Teleport;

use App\DataTransferObjects\WipResult;
use App\Enums\RepositoryRole;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\WipPush;
use App\Support\LocalLinkFiles;
use Illuminate\Contracts\Process\ProcessResult;

/**
 * Commits and pushes the work of one repository checkout in the sandbox, for a teleport down unless the caller gives another subject.
 * A rejected push is rebased onto the remote branch, or saved on a rescue branch when that conflicts.
 */
class RepositoryWip
{
    private const TELEPORT_SUBJECT = 'WIP: teleport to local machine [skip ci]';

    public function __construct(private readonly SandboxManager $sandboxes) {}

    /**
     * @throws SandboxCommandFailed With a message that carries no remote URL.
     */
    public function preserve(Thread $thread, ThreadRepository $repository, string $subject = self::TELEPORT_SUBJECT): WipResult
    {
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);

        if ($repository->role === RepositoryRole::Context || blank($repository->branch)) {
            return new WipResult(false, false, null);
        }

        if ($this->isMissing($thread, $repository)) {
            return new WipResult(false, false, null);
        }

        $isDirty = $this->isDirty($thread, $repository);
        $isAhead = $this->hasLocalCommits($thread, $repository);

        if (! $isDirty && ! $isAhead) {
            return new WipResult(false, false, null);
        }

        if ($isDirty) {
            $this->mustGit($thread, $repository, ['add', '-A'], 'add');
            $hasUnstaged = $this->unstageLocalLinks($thread, $repository);

            if (! $hasUnstaged || $this->git($thread, $repository, ['diff', '--cached', '--quiet'])->failed()) {
                $this->mustGit($thread, $repository, [...CommitAuthor::gitArguments($thread), 'commit', '-m', $subject . "\n\n" . $this->trailer()], 'commit');
            }
        }

        $isPushed = app(WipPush::class)->push(
            $thread,
            $repository->repo,
            (string) $repository->branch,
            fn (array $arguments): ProcessResult => $this->git($thread, $repository, $arguments),
            fn (string $operation, ProcessResult $result): SandboxCommandFailed => $this->failure($thread, $repository, $operation, $result),
            CommitAuthor::gitArguments($thread),
        );

        if (! $isPushed) {
            return new WipResult($isDirty, false, null, isHeld: true);
        }

        $sha = trim($this->mustGit($thread, $repository, ['rev-parse', 'HEAD'], 'rev-parse')->output());

        return new WipResult($isDirty, true, $sha);
    }

    /** The clone of a repository can fail, and then its folder is not there. A sandbox that does not answer says nothing. */
    public function isMissing(Thread $thread, ThreadRepository $repository): bool
    {
        return trim($this->sandboxes->exec($thread, ['sh', '-c', 'test -e "$1" || echo missing', 'sh', $repository->sandbox_path])->output()) === 'missing';
    }

    /**
     * @throws SandboxCommandFailed
     */
    public function isDirty(Thread $thread, ThreadRepository $repository): bool
    {
        return trim($this->mustGit($thread, $repository, ['status', '--porcelain'], 'status')->output()) !== '';
    }

    /**
     * @param  list<string>  $except  Branches on GitHub that do not count.
     *
     * @throws SandboxCommandFailed
     */
    public function hasLocalCommits(Thread $thread, ThreadRepository $repository, array $except = []): bool
    {
        return WipPush::hasLocalCommits(
            fn (array $arguments): ProcessResult => $this->git($thread, $repository, $arguments),
            fn (string $operation, ProcessResult $result): SandboxCommandFailed => $this->failure($thread, $repository, $operation, $result),
            $except,
        );
    }

    /** Leaves manifests that link a sandbox path out of the commit; returns whether any were unstaged. */
    private function unstageLocalLinks(Thread $thread, ThreadRepository $repository): bool
    {
        $unstaged = false;

        foreach (array_filter(explode("\n", trim($this->mustGit($thread, $repository, ['diff', '--cached', '--name-only'], 'diff')->output()))) as $name) {
            if (LocalLinkFiles::isManifest($name) && LocalLinkFiles::carriesLocalLink($this->mustGit($thread, $repository, ['diff', '--cached', '--', $name], 'diff')->output())) {
                $this->mustGit($thread, $repository, ['reset', '-q', '--', $name], 'reset');
                $unstaged = true;
            }
        }

        return $unstaged;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(Thread $thread, ThreadRepository $repository, array $arguments): ProcessResult
    {
        return $this->sandboxes->exec($thread, ['git', '-C', $repository->sandbox_path, ...$arguments]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function mustGit(Thread $thread, ThreadRepository $repository, array $arguments, string $operation): ProcessResult
    {
        $result = $this->git($thread, $repository, $arguments);

        if ($result->failed()) {
            throw $this->failure($thread, $repository, $operation, $result);
        }

        return $result;
    }

    private function failure(Thread $thread, ThreadRepository $repository, string $operation, ProcessResult $result): SandboxCommandFailed
    {
        $stderr = trim($result->errorOutput());
        $remote = trim($this->git($thread, $repository, ['remote', 'get-url', 'origin'])->output());

        if ($remote !== '') {
            $stderr = str_replace($remote, '[remote]', $stderr);
        }

        $stderr = mb_substr((string) preg_replace('#[a-z][a-z0-9+.-]*://\S+#i', '[url]', $stderr), 0, 500);

        return new SandboxCommandFailed("WIP {$operation} failed (exit {$result->exitCode()}): {$stderr}", (int) $result->exitCode());
    }

    private function trailer(): string
    {
        return 'Co-authored-by: Yak <' . config('yak.git_user_email') . '>';
    }
}
