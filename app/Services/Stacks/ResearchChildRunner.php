<?php

namespace App\Services\Stacks;

use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSandbox;
use RuntimeException;

/**
 * A research child is a second runner in its parent's container: it works in
 * a read-only git worktree at the parent's HEAD (or a read-only clone of
 * another repository when it was started for one), has its own config directory
 * and placeholder, and takes no awake slot of its own.
 */
class ResearchChildRunner
{
    /** Under the sandbox user's home, the one place the runner user can create directories. */
    private const WORKTREE_ROOT = '/home/yak/research';

    public function __construct(
        private readonly SandboxManager $sandboxes,
        private readonly ThreadSandbox $lifecycle,
        private readonly ThreadCommands $commands,
        private readonly SessionFileSync $sessions,
        private readonly ThreadGitHubCredentials $credentials,
        private readonly SandboxPlacement $placement,
    ) {}

    public static function worktreePath(Thread $child): string
    {
        return self::WORKTREE_ROOT . '/' . $child->name;
    }

    /**
     * Attaches the child to the parent's container and builds its worktree.
     * A parent that cannot wake up yet, or whose server takes nothing new, leaves the child queued.
     */
    public function prepare(Thread $child): void
    {
        $parent = $this->parentOf($child);

        if (! $this->placement->canBeCopied($parent) || ! $this->wake($parent)) {
            $child->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now()])->save();

            return;
        }

        $this->attach($child, $parent, [
            'claude_config_dir' => "/home/yak/.claude-{$child->id}",
            'queued_for_slot_at' => null,
        ]);

        $this->mustRun($parent, ['mkdir', '-p', $child->claude_config_dir]);
        $this->addWorktree($parent, $child);
    }

    public function start(Thread $child, ClaudeAccount $account, string $appendSystemPrompt): void
    {
        $this->commands->startRunner(
            $child,
            $account,
            $child->activeSession()?->session_id,
            $appendSystemPrompt,
            self::worktreePath($child),
        );
    }

    /**
     * Recreates the worktree at the parent's current HEAD for a later turn of a research child, restoring the
     * parent's sandbox first. Returns false while that sandbox cannot wake.
     */
    public function refreshWorktree(Thread $child): bool
    {
        $parent = $this->parentOf($child);

        if (! $this->wake($parent)) {
            return false;
        }

        $path = self::worktreePath($child);
        $this->sandboxes->exec($parent, ['bash', '-c', 'chmod -R u+w "$1" 2>/dev/null; git worktree remove --force "$1"; rm -rf "$1"', 'bash', $path]);
        $this->mustRun($parent, ['git', 'worktree', 'prune']);
        $this->addWorktree($parent, $child);
        $this->mustRun($parent, ['mkdir', '-p', $child->claude_config_dir]);

        $this->attach($child, $parent);

        $this->sessions->restoreIntoSandbox($child);

        return true;
    }

    /**
     * The child works in the sandbox of its parent, on the server where that sandbox is now.
     *
     * @param  array<string, mixed>  $with  written in the same step
     */
    private function attach(Thread $child, Thread $parent, array $with = []): void
    {
        $child->forceFill([
            'sandbox_container' => $parent->sandbox_container,
            'sandbox_host' => $parent->sandbox_host,
            'sandbox_state' => $parent->sandbox_state,
            'sandbox_state_changed_at' => now(),
            ...$with,
        ])->save();
    }

    private function addWorktree(Thread $parent, Thread $child): void
    {
        $path = self::worktreePath($child);

        if ($child->repo !== $parent->repo) {
            $this->cloneOtherRepository($parent, $child, $path);

            return;
        }

        $this->mustRun($parent, ['bash', '-c', 'mkdir -p "$(dirname "$1")" && git worktree add --detach "$1" HEAD && chmod -R a-w "$1"', 'bash', $path]);
    }

    /**
     * A read-only checkout of another repository, cloned with the sandbox's `gh` token
     * (minted fresh first; it covers every repository); the child gets no branch and can push nothing.
     */
    private function cloneOtherRepository(Thread $parent, Thread $child, string $path): void
    {
        $slug = (string) $child->repo;

        $this->credentials->install($parent);

        try {
            $this->mustRun($parent, ['bash', '-c', 'rm -rf "$1" && mkdir -p "$(dirname "$1")" && gh repo clone "$2" "$1" -- --depth 1 && chmod -R a-w "$1"', 'bash', $path, $slug]);
        } catch (RuntimeException $exception) {
            throw new RuntimeException("Yak could not check out {$slug} read-only for this research sub-thread. Is the repository added to Yak's GitHub app? " . $exception->getMessage(), previous: $exception);
        }
    }

    private function wake(Thread $parent): bool
    {
        $wake = $this->lifecycle->ensureAwake($parent);
        $parent->refresh();

        return $wake->ready;
    }

    private function parentOf(Thread $child): Thread
    {
        return Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);
    }

    /**
     * @param  list<string>  $command
     */
    private function mustRun(Thread $thread, array $command): void
    {
        $result = $this->sandboxes->exec($thread, $command);

        if ($result->failed()) {
            $stderr = trim($result->errorOutput());

            throw new RuntimeException("{$command[0]} failed in the sandbox (exit {$result->exitCode()})" . ($stderr === '' ? '' : ": {$stderr}"));
        }
    }
}
