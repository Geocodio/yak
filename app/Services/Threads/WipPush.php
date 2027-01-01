<?php

namespace App\Services\Threads;

use App\Enums\RepositoryRole;
use App\Models\Thread;
use App\Services\Threads\Secrets\SecretPushGuard;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Log;

/**
 * Pushes a sandbox checkout to its thread branch without ever forcing. A rejected push is rebased onto the
 * remote branch; when that conflicts with someone else's commits, the work goes to a sibling rescue branch
 * and the thread records it so the person sees where it went. The commits of a private thread stay in the sandbox until
 * its owner agreed to publish them.
 */
class WipPush
{
    public static function rescueBranch(string $branch): string
    {
        return "{$branch}-yak-wip";
    }

    /**
     * Whether the checkout has commits that no branch on GitHub has. A count that git cannot give is a failure: taken
     * for zero, the only copy of the work would be deleted.
     *
     * @param  Closure(list<string>): ProcessResult  $git
     * @param  Closure(string, ProcessResult): \Throwable  $failure
     * @param  list<string>  $except  Branches on GitHub that do not count.
     */
    public static function hasLocalCommits(Closure $git, Closure $failure, array $except = []): bool
    {
        $count = $git(['rev-list', '--count', 'HEAD', '--not', ...array_map(fn (string $branch): string => "--exclude=origin/{$branch}", $except), '--remotes=origin']);

        if ($count->failed() && ! self::isWithoutCommits($git)) {
            throw $failure('rev-list', $count);
        }

        return $count->successful() && (int) trim($count->output()) > 0;
    }

    /**
     * Whether nobody made a commit in the checkout yet, so that git knows no HEAD.
     *
     * @param  Closure(list<string>): ProcessResult  $git
     */
    public static function isWithoutCommits(Closure $git): bool
    {
        $status = $git(['status', '--porcelain', '--branch']);

        return $status->successful() && str_starts_with($status->output(), '## No commits yet on ');
    }

    /**
     * @param  Closure(list<string>): ProcessResult  $git  Runs git in the checkout being pushed.
     * @param  Closure(string, ProcessResult): \Throwable  $failure  Builds the error for a failed operation.
     * @param  list<string>  $identity  The `-c user.name=... -c user.email=...` arguments for the rebase.
     * @return bool False when the commits are held back.
     */
    public function push(Thread $thread, string $repo, string $branch, Closure $git, Closure $failure, array $identity): bool
    {
        return ThreadPublishGuard::publish($thread, fn () => $this->pushOrRescue($thread, $repo, $branch, $git, $failure, $identity), $repo);
    }

    /**
     * @param  Closure(list<string>): ProcessResult  $git
     * @param  Closure(string, ProcessResult): \Throwable  $failure
     * @param  list<string>  $identity
     */
    private function pushOrRescue(Thread $thread, string $repo, string $branch, Closure $git, Closure $failure, array $identity): void
    {
        $target = "HEAD:refs/heads/{$branch}";
        $refusal = app(SecretPushGuard::class)->refusal($thread, $git);

        if ($refusal !== null) {
            throw $failure('push', $refusal);
        }

        $first = $git(['push', 'origin', $target]);

        if ($first->successful()) {
            $this->recordPush($thread, $repo, $git);

            return;
        }

        // No remote branch to rebase onto means the rejection is not a divergence.
        if ($git(['fetch', 'origin', $branch])->failed()) {
            throw $failure('push', $first);
        }

        $remoteHead = trim($git(['rev-parse', '--short', 'FETCH_HEAD'])->output());
        $rebase = $git([...$identity, 'rebase', 'FETCH_HEAD']);

        if ($rebase->successful()) {
            $this->must($git, $failure, ['push', 'origin', $target], 'push');
            $this->recordPush($thread, $repo, $git);

            return;
        }

        $git(['rebase', '--abort']);

        $rescueBranch = self::rescueBranch($branch);
        $this->must($git, $failure, ['push', 'origin', "HEAD:refs/heads/{$rescueBranch}"], 'rescue push');

        $thread->forceFill(['wip_rescue' => [
            'repo' => $repo,
            'branch' => $branch,
            'rescue_branch' => $rescueBranch,
            'remote_commit' => $remoteHead,
            'at' => now()->toIso8601String(),
        ]])->save();

        Log::warning('Sandbox work conflicts with the thread branch, so it was pushed to a rescue branch', [
            'thread' => $thread->id,
            'branch' => $branch,
            'rescue_branch' => $rescueBranch,
            'remote_commit' => $remoteHead,
        ]);
    }

    /**
     * @param  Closure(list<string>): ProcessResult  $git
     */
    private function recordPush(Thread $thread, string $repo, Closure $git): void
    {
        $thread->repositories()->where('repo', $repo)->where('role', '!=', RepositoryRole::Context)->first()?->recordPush($thread, trim($git(['rev-parse', 'HEAD'])->output()));
    }

    /**
     * @param  Closure(list<string>): ProcessResult  $git
     * @param  Closure(string, ProcessResult): \Throwable  $failure
     * @param  list<string>  $arguments
     */
    private function must(Closure $git, Closure $failure, array $arguments, string $operation): void
    {
        $result = $git($arguments);

        if ($result->failed()) {
            throw $failure($operation, $result);
        }
    }
}
