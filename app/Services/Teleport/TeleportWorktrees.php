<?php

namespace App\Services\Teleport;

use App\Enums\RepositoryRole;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use Illuminate\Contracts\Process\ProcessResult;
use RuntimeException;

/**
 * Rebuilds the git worktrees of the subagents that a teleport up brings, at the same path in the checkout, so a
 * subagent finds its folder again. The CLI pushed each head to a ref outside refs/heads.
 */
class TeleportWorktrees
{
    private const REF_PREFIX = 'refs/yak/worktrees/';

    /** Keeps the worktree out of `git add -A` in the checkout, where it would become a submodule link. */
    private const IGNORE_SCRIPT = 'cd "$1" && mkdir -p .git/info && { grep -qxF "/$2/" .git/info/exclude 2>/dev/null || echo "/$2/" >> .git/info/exclude; }';

    public function __construct(private readonly SandboxManager $sandboxes) {}

    /**
     * Records on the teleport which worktrees held conflicting work on Yak, by path with the commit that has it.
     */
    public function prepare(Thread $thread, Teleport $teleport): void
    {
        /** @var list<array{path: string, branch: string, head_sha: string}> $worktrees */
        $worktrees = $teleport->payload['worktrees'] ?? [];

        if ($worktrees === []) {
            return;
        }

        $checkout = $this->checkoutOf($thread);
        $this->mustGit($thread, $checkout, ['fetch', 'origin', ...array_map(fn (array $worktree): string => self::REF_PREFIX . $worktree['branch'], $worktrees)], implode(', ', array_column($worktrees, 'path')));
        $conflicts = [];

        foreach ($worktrees as $worktree) {
            $path = "{$checkout}/{$worktree['path']}";

            // An earlier teleport can have left the worktree here with work of its own.
            if ($this->sandboxes->exec($thread, ['test', '-e', "{$path}/.git"])->successful()) {
                $conflicts[$worktree['path']] = $this->join($thread, $path, $worktree);

                continue;
            }

            $this->create($thread, $checkout, $worktree);
        }

        $teleport->forceFill(['payload' => [...($teleport->payload ?? []), 'worktree_conflicts' => array_filter($conflicts)]])->save();
    }

    /**
     * @param  array{path: string, branch: string, head_sha: string}  $worktree
     */
    private function create(Thread $thread, string $checkout, array $worktree): void
    {
        if ($this->sandboxes->exec($thread, ['sh', '-c', self::IGNORE_SCRIPT, 'sh', $checkout, $worktree['path']])->failed()) {
            throw $this->failure($worktree['path']);
        }

        $this->mustGit($thread, $checkout, ['worktree', 'prune'], $worktree['path']);
        $this->mustGit($thread, $checkout, ['worktree', 'add', '-B', $worktree['branch'], "{$checkout}/{$worktree['path']}", $worktree['head_sha']], $worktree['path']);
    }

    /**
     * Joins the work of the computer with the work that is here. Where they conflict, the files of the computer win,
     * because the subagent comes from there; the commit of Yak stays in the history and is returned.
     *
     * @param  array{path: string, branch: string, head_sha: string}  $worktree
     */
    private function join(Thread $thread, string $path, array $worktree): ?string
    {
        $name = $worktree['path'];
        $head = $worktree['head_sha'];
        $identity = CommitAuthor::gitArguments($thread);
        $this->commitLooseFiles($thread, $path, $name);

        if ($this->git($thread, $path, ['merge-base', '--is-ancestor', $head, 'HEAD'])->successful()
            || $this->git($thread, $path, [...$identity, 'merge', '--no-edit', $head])->successful()) {
            return null;
        }

        $this->git($thread, $path, ['merge', '--abort']);
        $onYak = trim($this->mustGit($thread, $path, ['rev-parse', 'HEAD'], $name)->output());

        if ($this->git($thread, $path, [...$identity, 'merge', '--no-edit', '-X', 'theirs', $head])->successful()) {
            return $onYak;
        }

        // One side deleted what the other changed, which no merge option settles.
        $this->git($thread, $path, ['merge', '--abort']);
        $joined = trim($this->mustGit($thread, $path, [...$identity, 'commit-tree', "{$head}^{tree}", '-p', $onYak, '-p', $head, '-m', 'Take the files from the computer over conflicting work on Yak'], $name)->output());
        $this->mustGit($thread, $path, ['merge', '--ff-only', $joined], $name);

        return $onYak;
    }

    private function commitLooseFiles(Thread $thread, string $path, string $name): void
    {
        if (trim($this->mustGit($thread, $path, ['status', '--porcelain'], $name)->output()) === '') {
            return;
        }

        $this->mustGit($thread, $path, ['add', '-A'], $name);
        $this->mustGit($thread, $path, [...CommitAuthor::gitArguments($thread), 'commit', '--no-verify', '-m', 'WIP: Yak subagent worktree [skip ci]'], $name);
    }

    private function checkoutOf(Thread $thread): string
    {
        return ThreadRepository::query()->where('thread_id', $thread->id)->where('role', RepositoryRole::Primary)->firstOrFail()->sandbox_path;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(Thread $thread, string $path, array $arguments): ProcessResult
    {
        return $this->sandboxes->exec($thread, ['git', '-C', $path, ...$arguments]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function mustGit(Thread $thread, string $path, array $arguments, string $name): ProcessResult
    {
        $result = $this->git($thread, $path, $arguments);

        if ($result->failed()) {
            throw $this->failure($name);
        }

        return $result;
    }

    private function failure(string $name): RuntimeException
    {
        return new RuntimeException("Bringing the subagent worktree {$name} to Yak failed.");
    }
}
