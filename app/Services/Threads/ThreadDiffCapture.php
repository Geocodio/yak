<?php

namespace App\Services\Threads;

use App\Enums\DiffFileStatus;
use App\Events\ThreadDiffUpdated;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxFrozen;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\RepositoryDiffCapture;
use App\Support\Numstat;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Stores the sandbox's diff against the merge base with the default branch, including
 * untracked files, as the thread's latest diff. Git runs against a temporary index so the
 * agent's own index is never touched.
 */
class ThreadDiffCapture
{
    public const MAX_FILES = 500;

    public function __construct(private readonly SandboxManager $sandboxes) {}

    /**
     * The largest patch stored for one file.
     */
    public static function maxFileBytes(): int
    {
        return intdiv((int) config('yak.threads.diff_max_bytes'), 4);
    }

    /**
     * Replaces the thread's previous diff. A failure is reported and leaves the previous diff in place; a sandbox that Yak pauses, stops or removes under the capture is not a failure.
     */
    public function capture(Thread $thread): ?ThreadDiff
    {
        $index = '/tmp/yak-diff-index-' . Str::random(12);

        try {
            $diff = $this->captureWithIndex($thread, $index);
        } catch (Throwable $exception) {
            if ($this->isSandboxGoingAway($thread, $exception)) {
                // The end of a turn can pause or remove the sandbox while the capture runs; like a paused sandbox, it keeps the previous diff.
                Log::info('The diff capture stopped because the sandbox went away', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
            } else {
                report($exception);
            }

            return null;
        } finally {
            try {
                $this->sandboxes->exec($thread, ['rm', '-f', $index]);
            } catch (Throwable) {
                // The temporary index lives in /tmp and goes away with the sandbox.
            }
        }

        ThreadDiffUpdated::dispatch($thread, $diff);

        return $diff;
    }

    public function isSandboxGoingAway(Thread $thread, Throwable $exception): bool
    {
        return $exception instanceof SandboxFrozen
            || ($exception instanceof SandboxCommandFailed && app(ThreadSandbox::class)->isChangingOrGone($thread));
    }

    private function captureWithIndex(Thread $thread, string $index): ThreadDiff
    {
        // The workspace holds files, not changes: the thread's own diff stays empty.
        $snapshot = $thread->isWorkspaceOnly()
            ? ['baseSha' => '', 'headSha' => '', 'rows' => [], 'isTruncated' => false]
            : $this->inspect($thread, $index, (string) $thread->repo, null);
        ['baseSha' => $baseSha, 'headSha' => $headSha, 'rows' => $rows, 'isTruncated' => $isTruncated] = $snapshot;
        $repositoryDiffs = app(RepositoryDiffCapture::class);
        $extras = $repositoryDiffs->inspect($thread, $index);

        // Two captures of a thread can overlap when a turn ends. Each replaces the whole diff, one after the other.
        return DB::transaction(function () use ($thread, $baseSha, $headSha, $rows, $isTruncated, $repositoryDiffs, $extras): ThreadDiff {
            Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->lockForUpdate()->value('id');
            ThreadDiff::query()->where('thread_id', $thread->id)->delete();

            $diff = ThreadDiff::query()->create([
                'thread_id' => $thread->id,
                'task_run_id' => $thread->runs()->max('id'),
                'base_sha' => $baseSha,
                'head_sha' => $headSha,
                'files_count' => count($rows),
                'additions' => array_sum(array_column($rows, 'additions')),
                'deletions' => array_sum(array_column($rows, 'deletions')),
                'is_truncated' => $isTruncated,
                'captured_at' => now(),
            ]);

            $diff->files()->createMany($rows);
            $repositoryDiffs->store($diff, $extras);

            return $diff;
        });
    }

    /**
     * Diffs one checkout against the merge base with its repository's default branch.
     * A null directory is the primary repository, which is the sandbox's working directory.
     *
     * @return array{baseSha: string, headSha: string, rows: list<array<string, mixed>>, isTruncated: bool}
     */
    public function inspect(Thread $thread, string $index, string $slug, ?string $directory): array
    {
        $defaultBranch = Repository::query()->where('slug', $slug)->value('default_branch') ?: 'main';
        $env = ['GIT_INDEX_FILE' => $index];

        $headSha = trim($this->git($thread, $directory, ['rev-parse', 'HEAD'])->output());
        // A failed fetch keeps the old copy of the default branch as the base.
        $this->sandboxes->exec($thread, ['git', ...$this->directoryArguments($directory), 'fetch', '--no-tags', 'origin', "+refs/heads/{$defaultBranch}:refs/remotes/origin/{$defaultBranch}"]);
        $mergeBase = $this->sandboxes->exec($thread, ['git', ...$this->directoryArguments($directory), 'merge-base', 'HEAD', "origin/{$defaultBranch}"]);
        $baseSha = $mergeBase->successful() && trim($mergeBase->output()) !== '' ? trim($mergeBase->output()) : $headSha;

        $this->git($thread, $directory, ['read-tree', 'HEAD'], $env);
        $this->git($thread, $directory, ['add', '-A'], $env);

        $statuses = $this->parseNameStatus($this->git($thread, $directory, ['diff', '--cached', '-M', '--name-status', '-z', $baseSha], $env)->output());
        $counts = Numstat::parse($this->git($thread, $directory, ['diff', '--cached', '-M', '--numstat', '-z', $baseSha], $env)->output());

        $maxFile = self::maxFileBytes();
        $maxTotal = (int) config('yak.threads.diff_max_bytes');
        $stored = 0;
        $isTruncated = false;
        $rows = [];
        $sizeSpecs = [];

        foreach ($statuses as $position => $file) {
            [$additions, $deletions] = $counts[$file['path']] ?? [null, null];
            $isBinary = $additions === null;
            $patch = null;
            $isTooLarge = false;

            if (! $isBinary && ($position >= self::MAX_FILES || $stored >= $maxTotal)) {
                // Past either cap no patch is stored, so the per-file git command is skipped too.
                $isTooLarge = true;
                $isTruncated = true;
            } elseif (! $isBinary) {
                $paths = array_values(array_filter([$file['oldPath'], $file['path']], fn (?string $path): bool => $path !== null));
                $patch = $this->git($thread, $directory, ['diff', '--cached', '-M', $baseSha, '--', ...$paths], $env)->output();

                if (strlen($patch) > $maxFile) {
                    $isTooLarge = true;
                } elseif ($stored + strlen($patch) > $maxTotal) {
                    $isTooLarge = true;
                    $isTruncated = true;
                }

                if ($isTooLarge) {
                    $patch = null;
                } else {
                    $stored += strlen($patch);
                    $patch = mb_scrub($patch, 'UTF-8');
                }
            }

            if ($isBinary && ! str_contains($file['path'], "\n")) {
                // A deleted file has no new side: its size is the base blob's.
                $sizeSpecs[count($rows)] = $file['status'] === DiffFileStatus::Deleted ? "{$baseSha}:{$file['path']}" : ":{$file['path']}";
            }

            $rows[] = [
                'path' => mb_scrub($file['path'], 'UTF-8'),
                'old_path' => $file['oldPath'] === null ? null : mb_scrub($file['oldPath'], 'UTF-8'),
                'status' => $file['status']->value,
                'additions' => $additions,
                'deletions' => $deletions,
                'is_binary' => $isBinary,
                'size_bytes' => null,
                'is_too_large' => $isTooLarge,
                'patch' => $patch,
            ];
        }

        $rowIndexes = array_keys($sizeSpecs);

        foreach ($this->binarySizes($thread, $directory, array_values($sizeSpecs), $env) as $position => $size) {
            $rows[$rowIndexes[$position]]['size_bytes'] = $size;
        }

        return ['baseSha' => $baseSha, 'headSha' => $headSha, 'rows' => $rows, 'isTruncated' => $isTruncated];
    }

    /**
     * Byte sizes of the given git object names in one sandbox command, in order; null where git cannot say.
     *
     * @param  list<string>  $specs
     * @param  array<string, string>  $env
     * @return list<int|null>
     */
    private function binarySizes(Thread $thread, ?string $directory, array $specs, array $env): array
    {
        $sizes = array_fill(0, count($specs), null);

        if ($specs === []) {
            return $sizes;
        }

        try {
            $command = 'printf "%s\n" "$@" | git ' . ($directory === null ? '' : '-C "$YAK_DIFF_DIRECTORY" ') . 'cat-file --batch-check';
            $result = $this->sandboxes->exec($thread, ['sh', '-c', $command, 'sh', ...$specs], null, $env + ($directory === null ? [] : ['YAK_DIFF_DIRECTORY' => $directory]));
        } catch (SandboxFrozen $exception) {
            throw $exception;
        } catch (Throwable) {
            return $sizes;
        }

        $lines = $result->successful() ? explode("\n", rtrim($result->output(), "\n")) : [];

        // Each output line is "<name> <size>" or "<name> missing", in input order.
        foreach ($lines as $index => $line) {
            if ($index < count($sizes)) {
                $size = substr($line, (int) strrpos($line, ' ') + 1);
                $sizes[$index] = ctype_digit($size) ? (int) $size : null;
            }
        }

        return $sizes;
    }

    /**
     * @return list<string>
     */
    private function directoryArguments(?string $directory): array
    {
        return $directory === null ? [] : ['-C', $directory];
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env
     */
    private function git(Thread $thread, ?string $directory, array $arguments, array $env = []): ProcessResult
    {
        $result = $this->sandboxes->exec($thread, ['git', ...$this->directoryArguments($directory), ...$arguments], null, $env);

        if ($result->failed()) {
            // Remotes can embed credentials, so no URL survives into the message.
            $stderr = mb_substr((string) preg_replace('#[a-z][a-z0-9+.-]*://\S+#i', '[url]', trim($result->errorOutput())), 0, 500);

            throw new RuntimeException("Diff command failed for thread {$thread->id} (exit {$result->exitCode()}): {$stderr}");
        }

        return $result;
    }

    /**
     * @return list<array{path: string, oldPath: string|null, status: DiffFileStatus}>
     */
    private function parseNameStatus(string $output): array
    {
        $tokens = explode("\0", rtrim($output, "\0\n"));
        $files = [];

        for ($i = 0; $i < count($tokens) && $tokens[$i] !== ''; $i++) {
            $code = $tokens[$i][0];

            if ($code === 'R' || $code === 'C') {
                $files[] = ['path' => $tokens[$i + 2], 'oldPath' => $tokens[$i + 1], 'status' => DiffFileStatus::Renamed];
                $i += 2;

                continue;
            }

            $files[] = [
                'path' => $tokens[++$i],
                'oldPath' => null,
                'status' => match ($code) {
                    'A' => DiffFileStatus::Added,
                    'D' => DiffFileStatus::Deleted,
                    default => DiffFileStatus::Modified,
                },
            ];
        }

        return $files;
    }
}
