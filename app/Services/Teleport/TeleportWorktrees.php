<?php

namespace App\Services\Teleport;

use App\Enums\RepositoryRole;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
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

    public function prepare(Thread $thread, Teleport $teleport): void
    {
        $worktrees = $teleport->payload['worktrees'] ?? [];

        if ($worktrees === []) {
            return;
        }

        $checkout = ThreadRepository::query()->where('thread_id', $thread->id)->where('role', RepositoryRole::Primary)->firstOrFail()->sandbox_path;

        foreach ($worktrees as $worktree) {
            $path = "{$checkout}/{$worktree['path']}";

            $this->run($thread, $worktree['path'], ['sh', '-c', self::IGNORE_SCRIPT, 'sh', $checkout, $worktree['path']]);
            $this->run($thread, $worktree['path'], ['git', '-C', $checkout, 'fetch', 'origin', self::REF_PREFIX . $worktree['branch']]);

            // An earlier teleport can have left the worktree here with work of its own, so it only moves forward.
            if ($this->sandboxes->exec($thread, ['test', '-e', "{$path}/.git"])->successful()) {
                $this->run($thread, $worktree['path'], ['git', '-C', $path, 'merge', '--ff-only', $worktree['head_sha']]);

                continue;
            }

            $this->run($thread, $worktree['path'], ['git', '-C', $checkout, 'worktree', 'prune']);
            $this->run($thread, $worktree['path'], ['git', '-C', $checkout, 'worktree', 'add', '-B', $worktree['branch'], $path, $worktree['head_sha']]);
        }
    }

    /**
     * @param  list<string>  $command
     */
    private function run(Thread $thread, string $path, array $command): void
    {
        if ($this->sandboxes->exec($thread, $command)->failed()) {
            throw new RuntimeException("Bringing the subagent worktree {$path} to Yak failed.");
        }
    }
}
