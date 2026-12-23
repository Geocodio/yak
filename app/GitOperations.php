<?php

namespace App;

use App\Contracts\SandboxShell;
use App\Models\YakTask;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Static helpers for git-related work that runs in the yak app container.
 *
 * Repos no longer live on the host — the agent clones, branches, and pushes
 * inside its Incus sandbox via `IncusSandboxManager::run()`. The only piece
 * the host still owns is naming the branch consistently, which jobs use to
 * tell the sandbox what branch to create.
 */
class GitOperations
{
    /**
     * Git errors that come from a brief network blip (a DNS lookup or connection that timed out) and clear by
     * themselves.
     */
    private const string TRANSIENT_NETWORK_ERROR = '/Could not resolve host|Connection timed out|Failed to connect to|Operation timed out|Temporary failure in name resolution|Connection reset by peer|early EOF/i';

    /**
     * Runs a git command in a sandbox with {@see retryNetworkErrors()}.
     */
    public static function runRetryingNetworkErrors(SandboxShell $sandbox, string $containerName, string $command, int $timeout): ProcessResult
    {
        return self::retryNetworkErrors(fn (): ProcessResult => $sandbox->run($containerName, $command, timeout: $timeout));
    }

    /**
     * Runs a git command, and runs it again, up to three times in all, while it fails with a network error that
     * clears by itself. Any other result, success or not, is returned at once.
     *
     * @param  Closure(): ProcessResult  $command
     */
    public static function retryNetworkErrors(Closure $command): ProcessResult
    {
        foreach ([2, 5] as $waitSeconds) {
            $result = $command();

            if ($result->successful() || ! self::isNetworkError($result->errorOutput())) {
                return $result;
            }

            Sleep::for($waitSeconds)->seconds();
        }

        return $command();
    }

    /**
     * Whether a git error comes from the network and clears by itself, so nobody has to act on it.
     */
    public static function isNetworkError(string $error): bool
    {
        return preg_match(self::TRANSIENT_NETWORK_ERROR, $error) === 1;
    }

    /**
     * The branch of a task's first run: from its external id, or from its public id in a public repository, whose
     * branch names hold no ticket or channel id.
     */
    public static function taskBranchName(YakTask $task, bool $isPublic): string
    {
        return self::branchName($isPublic ? (string) $task->public_id : (string) $task->external_id);
    }

    /**
     * Generate a safe git branch name from an external ID.
     *
     * Sanitizes special characters that are invalid in git branch names.
     */
    public static function branchName(string $externalId): string
    {
        $name = $externalId;

        // Replace characters invalid in git branch names with hyphens
        $name = (string) preg_replace('/[\s~^:?*\[\]\\\\@{}<>|!"\'`#$%&()+=,;]/', '-', $name);

        // Collapse consecutive dots (git disallows "..")
        $name = (string) preg_replace('/\.{2,}/', '.', $name);

        // Collapse consecutive hyphens
        $name = (string) preg_replace('/-{2,}/', '-', $name);

        // Collapse consecutive slashes
        $name = (string) preg_replace('/\/{2,}/', '/', $name);

        // Remove leading/trailing hyphens, dots, and slashes
        $name = trim($name, '-./');

        // Remove ".lock" suffix (git disallows branch names ending in .lock)
        if (str_ends_with($name, '.lock')) {
            $name = substr($name, 0, -5);
        }

        // Fallback for empty result
        if ($name === '') {
            $name = 'task';
        }

        return "yak/{$name}";
    }

    /**
     * Return the first branch name not already present on the remote.
     *
     * If the base name is free, it's returned as-is. Otherwise a counter
     * suffix (`-2`, `-3`, ...) is appended until an unused name is found.
     * This prevents retried tasks from clobbering branches pushed by
     * previous attempts.
     *
     * @param  callable(string): bool  $existsOnRemote  Tests whether a given branch exists on the remote.
     */
    public static function resolveAvailableBranchName(string $baseName, callable $existsOnRemote, int $maxAttempts = 100): string
    {
        if (! $existsOnRemote($baseName)) {
            return $baseName;
        }

        for ($counter = 2; $counter <= $maxAttempts; $counter++) {
            $candidate = "{$baseName}-{$counter}";

            if (! $existsOnRemote($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException("Unable to find an available branch name for '{$baseName}' within {$maxAttempts} attempts.");
    }

    /**
     * Returns true when HEAD inside the sandbox has at least one commit
     * ahead of `origin/{defaultBranch}`. Used to distinguish "Claude
     * actually wrote code" from "Claude answered without changing files".
     */
    public static function hasNewCommits(
        SandboxShell $sandbox,
        string $containerName,
        string $workspacePath,
        string $defaultBranch,
    ): bool {
        $result = $sandbox->run(
            $containerName,
            "cd {$workspacePath} && git rev-list --count origin/{$defaultBranch}..HEAD",
            timeout: 15,
        );

        if ($result->exitCode() !== 0) {
            throw new RuntimeException(
                "hasNewCommits failed (exit {$result->exitCode()}): " . $result->errorOutput()
            );
        }

        return (int) trim($result->output()) > 0;
    }

    /**
     * Commits, files and line counts HEAD carries beyond `$baseRef`, for
     * the run record. Telemetry only, so any git failure yields zeros
     * rather than an exception.
     *
     * @return array{commits: int, files: int, insertions: int, deletions: int}
     */
    public static function changeStats(
        SandboxShell $sandbox,
        string $containerName,
        string $workspacePath,
        string $baseRef,
    ): array {
        $stats = ['commits' => 0, 'files' => 0, 'insertions' => 0, 'deletions' => 0];

        try {
            $count = $sandbox->run(
                $containerName,
                "cd {$workspacePath} && git rev-list --count {$baseRef}..HEAD",
                timeout: 15,
            );

            if ($count->exitCode() === 0) {
                $stats['commits'] = (int) trim($count->output());
            }

            $diff = $sandbox->run(
                $containerName,
                "cd {$workspacePath} && git diff --shortstat {$baseRef}...HEAD",
                timeout: 30,
            );

            if ($diff->exitCode() === 0) {
                $summary = trim($diff->output());

                if (preg_match('/(\d+) files? changed/', $summary, $m)) {
                    $stats['files'] = (int) $m[1];
                }
                if (preg_match('/(\d+) insertions?\(\+\)/', $summary, $m)) {
                    $stats['insertions'] = (int) $m[1];
                }
                if (preg_match('/(\d+) deletions?\(-\)/', $summary, $m)) {
                    $stats['deletions'] = (int) $m[1];
                }
            }
        } catch (\Throwable) {
            // Stats are best-effort.
        }

        return $stats;
    }

    /**
     * Returns true when the sandbox working tree has uncommitted changes.
     *
     * Paired with hasNewCommits to catch the "agent edited files but
     * forgot to commit" failure mode. Yak's global gitignore excludes
     * .yak-artifacts/, so capture files never show up here.
     */
    public static function hasUncommittedChanges(
        SandboxShell $sandbox,
        string $containerName,
        string $workspacePath,
    ): bool {
        $result = $sandbox->run(
            $containerName,
            "cd {$workspacePath} && git status --porcelain",
            timeout: 15,
        );

        if ($result->exitCode() !== 0) {
            throw new RuntimeException(
                "hasUncommittedChanges failed (exit {$result->exitCode()}): " . $result->errorOutput()
            );
        }

        return trim($result->output()) !== '';
    }
}
