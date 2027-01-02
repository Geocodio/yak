<?php

namespace App\Services\Teleport;

use App\Enums\RepositoryRole;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Secrets\SecretPushGuard;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Arr;
use RuntimeException;

/**
 * The git worktrees of the subagents that a teleport up brought. They are rebuilt at the same path in the checkout, so a
 * subagent finds its folder again. The branch of the thread does not hold their work, so it is saved on branches of its
 * own before a sandbox goes away and for a teleport down.
 */
class TeleportWorktrees
{
    private const REF_PREFIX = 'refs/yak/worktrees/';

    /** Keeps the worktree out of `git add -A` in the checkout, where it would become a submodule link. */
    private const IGNORE_SCRIPT = 'cd "$1" && mkdir -p .git/info && { grep -qxF "/$2/" .git/info/exclude 2>/dev/null || echo "/$2/" >> .git/info/exclude; }';

    /** Where Claude Code makes the worktree of a subagent. */
    private const CLAUDE_FOLDER = '.claude/worktrees';

    public function __construct(private readonly SandboxManager $sandboxes) {}

    /**
     * Has the thread keep the worktrees of its subagents, also of those that Claude starts again on Yak. A thread that
     * never moved a subagent with a worktree has null instead of a list.
     *
     * @param  array<string, mixed>  $payload  the payload of a teleport up
     */
    public static function track(Thread $thread, array $payload): void
    {
        // A thread without a repository has no GitHub to save the work to.
        if ($thread->isWorkspaceOnly()) {
            return;
        }

        if (($payload['worktrees'] ?? []) !== [] || array_filter(array_column($payload['agents'] ?? [], 'restart')) !== []) {
            $thread->moved_worktrees ??= [];
        }
    }

    /**
     * Records on the thread every worktree and, for conflicting work, the commit of Yak that gave way.
     */
    public function prepare(Thread $thread, Teleport $teleport): void
    {
        /** @var list<array{path: string, branch: string, head_sha: string}> $worktrees */
        $worktrees = $teleport->payload['worktrees'] ?? [];

        if ($worktrees === [] && $thread->moved_worktrees === null) {
            return;
        }

        $checkout = $this->checkoutOf($thread);
        $this->ignore($thread, $checkout, self::CLAUDE_FOLDER);

        if ($worktrees === []) {
            return;
        }

        $this->mustGit($thread, $checkout, ['fetch', 'origin', ...array_map(fn (array $worktree): string => self::REF_PREFIX . $worktree['branch'], $worktrees)], implode(', ', array_column($worktrees, 'path')));

        foreach ($worktrees as $worktree) {
            $path = "{$checkout}/{$worktree['path']}";
            $known = array_column($thread->moved_worktrees ?? [], null, 'path');
            $replaced = $known[$worktree['path']]['replaced_commit'] ?? null;

            if (isset($known[$worktree['path']]['is_missing'])) {
                $this->bringSavedWorkBack($thread, $checkout, $known[$worktree['path']]);
            }

            // An earlier teleport can have left the worktree here with work of its own.
            if ($this->sandboxes->exec($thread, ['test', '-e', "{$path}/.git"])->successful()) {
                $replaced = $this->join($thread, $path, $worktree) ?? $replaced;
            } else {
                $this->create($thread, $checkout, $worktree);
            }

            // Stored at once: a retry after a later failure finds the join done and could not tell Claude about it.
            $known[$worktree['path']] = [
                'path' => $worktree['path'],
                'branch' => $worktree['branch'],
                'head_sha' => $worktree['head_sha'],
                'saved_branch' => $known[$worktree['path']]['saved_branch'] ?? null,
                ...($replaced === null ? [] : ['replaced_commit' => $replaced]),
            ];
            $thread->forceFill(['moved_worktrees' => array_values($known)])->save();
        }
    }

    /**
     * Rebuilds a worktree that this sandbox could not get back before, so the work Yak did in it is joined too. When
     * that fails again, its branch on GitHub stays known.
     *
     * @param  array{path: string, branch: string, head_sha: string, saved_branch: string|null}  $worktree
     */
    private function bringSavedWorkBack(Thread $thread, string $checkout, array $worktree): void
    {
        if ($worktree['saved_branch'] !== null && $this->git($thread, $checkout, ['fetch', 'origin', $worktree['saved_branch']])->successful()) {
            rescue(fn () => $this->create($thread, $checkout, $worktree));
        }
    }

    /**
     * Claude has been told in the environment note which commits of Yak gave way to files from the computer.
     */
    public function forgetReplaced(Thread $thread): void
    {
        if (filled($thread->moved_worktrees)) {
            $thread->forceFill(['moved_worktrees' => array_map(fn (array $worktree): array => Arr::except($worktree, 'replaced_commit'), $thread->moved_worktrees)])->save();
        }
    }

    /**
     * Commits the work in every worktree and pushes what the thread's branch lacks to a branch beside it. One
     * that Claude removed is forgotten once GitHub has its work on the thread's branch or the default branch: until
     * then a merge of it can still wait for its push. One that this sandbox never got back is kept.
     *
     * @return bool True when work is held back, so this sandbox has the only copy of it.
     */
    public function save(Thread $thread): bool
    {
        if ($thread->moved_worktrees === null) {
            return false;
        }

        $checkout = $this->checkoutOf($thread);
        $defaultBranch = Repository::query()->where('slug', $thread->repo)->value('default_branch') ?: 'main';
        $isHeld = false;
        $kept = [];

        foreach ($this->withClaudesOwn($thread, $checkout) as $worktree) {
            $path = "{$checkout}/{$worktree['path']}";

            $lookup = $this->sandboxes->exec($thread, ['test', '-e', "{$path}/.git"]);

            // Only 1 says that it is not there. Work in it would be forgotten after any other failure.
            if ($lookup->failed() && $lookup->exitCode() !== 1) {
                throw $this->failure($worktree['path']);
            }

            if ($lookup->failed()) {
                if ($worktree['is_missing'] ?? false) {
                    $kept[] = $worktree;
                } elseif ($worktree['saved_branch'] !== null && ! $this->isMerged($thread, $checkout, $worktree['head_sha'], $defaultBranch)) {
                    $kept[] = [...$worktree, 'is_removed' => true];
                }

                continue;
            }

            unset($worktree['is_missing'], $worktree['is_removed']);
            $this->commitLooseFiles($thread, $path, $worktree['path']);
            $worktree['head_sha'] = trim($this->mustGit($thread, $path, ['rev-parse', 'HEAD'], $worktree['path'])->output());

            // Only the thread's branch and the default branch are sure to be in a new sandbox.
            if ((int) trim($this->mustGit($thread, $path, ['rev-list', '--ignore-missing', '--count', 'HEAD', '--not', "refs/remotes/origin/{$thread->branch}", "refs/remotes/origin/{$defaultBranch}"], $worktree['path'])->output()) > 0) {
                $isPushed = ThreadPublishGuard::publish($thread, function () use ($thread, $path, &$worktree): void {
                    $worktree['saved_branch'] = $this->push($thread, $path, $worktree);
                }, $thread->repo);
                $isHeld = $isHeld || ! $isPushed;
            }

            $kept[] = $worktree;
        }

        $thread->forceFill(['moved_worktrees' => $kept])->save();

        return $isHeld;
    }

    /**
     * Whether the thread's branch has the work, also squashed or cherry-picked, or the default branch has its commits. A
     * squash into the default branch does not count: the thread can still move to the commits themselves and need a push.
     */
    private function isMerged(Thread $thread, string $checkout, string $sha, string $defaultBranch): bool
    {
        if ($this->git($thread, $checkout, ['merge-base', '--is-ancestor', $sha, "refs/remotes/origin/{$defaultBranch}"])->successful()) {
            return true;
        }

        $merged = $this->git($thread, $checkout, ['merge-tree', '--write-tree', "refs/remotes/origin/{$thread->branch}", $sha]);

        return $merged->successful() && trim($merged->output()) === trim($this->git($thread, $checkout, ['rev-parse', "refs/remotes/origin/{$thread->branch}^{tree}"])->output());
    }

    /**
     * A new sandbox has none of the worktrees until {@see restore()} rebuilt them, which a restore that stops earlier
     * never reaches.
     */
    public function markMissing(Thread $thread): void
    {
        if (filled($thread->moved_worktrees)) {
            $thread->forceFill(['moved_worktrees' => array_map(fn (array $worktree): array => [...$worktree, 'is_missing' => true], $thread->moved_worktrees)])->save();
        }
    }

    /**
     * Rebuilds the worktrees in a new sandbox.
     *
     * @return list<string> what happened to each, for the output of the restore
     */
    public function restore(Thread $thread): array
    {
        if ($thread->moved_worktrees === null) {
            return [];
        }

        $checkout = $this->checkoutOf($thread);
        rescue(fn () => $this->ignore($thread, $checkout, self::CLAUDE_FOLDER));
        $lines = [];
        $restored = [];

        foreach ($thread->moved_worktrees as $worktree) {
            unset($worktree['is_missing']);

            // Claude removed it, so only its branch stays known.
            if ($worktree['is_removed'] ?? false) {
                $restored[] = $worktree;

                continue;
            }

            try {
                if ($worktree['saved_branch'] !== null) {
                    $this->mustGit($thread, $checkout, ['fetch', 'origin', $worktree['saved_branch']], $worktree['path']);
                }

                $this->create($thread, $checkout, $worktree);
                $lines[] = "Rebuilt the subagent worktree {$worktree['path']}";
            } catch (RuntimeException) {
                $worktree['is_missing'] = true;
                $lines[] = "Could not rebuild the subagent worktree {$worktree['path']}" . ($worktree['saved_branch'] === null ? '' : ". Its work is on the branch {$worktree['saved_branch']}");
            }

            $restored[] = $worktree;
        }

        $thread->forceFill(['moved_worktrees' => $restored])->save();

        return $lines;
    }

    /**
     * Never forced: when somebody else pushed to the branch, the work goes to one that carries its commit.
     *
     * @param  array{path: string, branch: string, head_sha: string, saved_branch: string|null}  $worktree
     */
    private function push(Thread $thread, string $path, array $worktree): string
    {
        $branch = "{$thread->branch}-{$worktree['branch']}";
        $refusal = app(SecretPushGuard::class)->refusal($thread, fn (array $arguments) => $this->git($thread, $path, $arguments));

        if ($refusal !== null) {
            throw new SandboxCommandFailed(trim($refusal->errorOutput()), (int) $refusal->exitCode());
        }

        if ($this->git($thread, $path, ['push', 'origin', "HEAD:refs/heads/{$branch}"])->failed()) {
            $branch .= '-' . substr($worktree['head_sha'], 0, 7);
            $this->mustGit($thread, $path, ['push', 'origin', "HEAD:refs/heads/{$branch}"], $worktree['path']);
        }

        return $branch;
    }

    /**
     * @param  array{path: string, branch: string, head_sha: string}  $worktree
     */
    private function create(Thread $thread, string $checkout, array $worktree): void
    {
        $this->ignore($thread, $checkout, $worktree['path']);
        $this->mustGit($thread, $checkout, ['worktree', 'prune'], $worktree['path']);
        $this->mustGit($thread, $checkout, ['worktree', 'add', '-B', $worktree['branch'], "{$checkout}/{$worktree['path']}", $worktree['head_sha']], $worktree['path']);
    }

    private function ignore(Thread $thread, string $checkout, string $folder): void
    {
        if ($this->sandboxes->exec($thread, ['sh', '-c', self::IGNORE_SCRIPT, 'sh', $checkout, $folder])->failed()) {
            throw $this->failure($folder);
        }
    }

    /**
     * The known worktrees and the ones that Claude made in this sandbox since.
     *
     * @return list<array{path: string, branch: string, head_sha: string, saved_branch: string|null, is_missing?: bool, is_removed?: bool, replaced_commit?: string}>
     */
    private function withClaudesOwn(Thread $thread, string $checkout): array
    {
        $worktrees = array_column($thread->moved_worktrees ?? [], null, 'path');
        $listed = $this->mustGit($thread, $checkout, ['worktree', 'list', '--porcelain'], self::CLAUDE_FOLDER)->output();

        foreach (explode("\n\n", trim($listed)) as $block) {
            if (preg_match('/^worktree (.+)$/m', $block, $folder) !== 1 || preg_match('/^HEAD ([0-9a-f]+)$/m', $block, $head) !== 1 || ! str_starts_with($folder[1], "{$checkout}/" . self::CLAUDE_FOLDER . '/')) {
                continue;
            }

            $path = substr($folder[1], strlen($checkout) + 1);
            $branch = preg_match('#^branch refs/heads/(.+)$#m', $block, $name) === 1 ? $name[1] : basename($path);
            $worktrees[$path] ??= ['path' => $path, 'branch' => $branch, 'head_sha' => $head[1], 'saved_branch' => null];
        }

        return array_values($worktrees);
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
            || $this->git($thread, $path, [...$identity, 'merge', '--no-verify', '--no-edit', $head])->successful()) {
            return null;
        }

        $this->git($thread, $path, ['merge', '--abort']);
        $onYak = trim($this->mustGit($thread, $path, ['rev-parse', 'HEAD'], $name)->output());

        if ($this->git($thread, $path, [...$identity, 'merge', '--no-verify', '--no-edit', '-X', 'theirs', $head])->successful()) {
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

    /** The jobs of both directions show the message of this exception to the person. */
    private function failure(string $name): SandboxCommandFailed
    {
        return new SandboxCommandFailed("Moving the subagent worktree {$name} failed.");
    }
}
