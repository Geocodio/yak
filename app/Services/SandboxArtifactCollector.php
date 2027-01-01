<?php

namespace App\Services;

use App\Contracts\SandboxShell;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\YakTask;
use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Collects .yak-artifacts/ from a sandbox container to host storage.
 *
 * Must be called BEFORE the sandbox is destroyed, since the files
 * only exist inside the container's filesystem.
 */
class SandboxArtifactCollector
{
    /**
     * Runs a collect-and-persist section as the only one for this task.
     * The turn finisher and the run's finish job both collect for the same
     * task; the second one waits, then finds the files already persisted.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function exclusive(YakTask $task, callable $callback, int $waitSeconds = 120): mixed
    {
        return Cache::lock("artifacts:collect:{$task->id}", 300)->block($waitSeconds, $callback);
    }

    /**
     * Pull all artifacts from the sandbox to the local artifacts disk.
     *
     * Files are stored at {task_id}/{filename} on the artifacts disk,
     * ready for ProcessCIResultJob to process them.
     *
     * @param  bool  $isStrict  throws when the files cannot be pulled, for a caller that tries again
     */
    public static function collect(SandboxShell $sandbox, string $containerName, YakTask $task, ?string $workspacePath = null, bool $isStrict = false): void
    {
        $workspacePath ??= IncusSandboxManager::workspacePath();
        $remotePath = "{$workspacePath}/.yak-artifacts";

        if (! $sandbox->fileExists($containerName, $remotePath)) {
            return;
        }

        $localDir = Storage::disk('artifacts')->path((string) $task->id);

        if (! is_dir($localDir)) {
            mkdir($localDir, 0755, true);
        }

        // `incus file pull -r` creates a `.yak-artifacts` subdir at the
        // destination and errors out if it already exists. On a retry
        // (first attempt failed mid-run, or registered Artifact rows were
        // never created) that stale dir would block every subsequent
        // collection. Wipe it so the current run wins.
        $staleDir = $localDir . '/.yak-artifacts';
        if (File::isDirectory($staleDir)) {
            File::deleteDirectory($staleDir);
        }

        // The agent controls what the archive holds, so it is unpacked in an empty folder of its own, and only the
        // folder that was asked for moves on, without its links.
        $staging = $localDir . '/.pull-' . bin2hex(random_bytes(8));
        mkdir($staging, 0755);

        try {
            $sandbox->pullDirectory($containerName, $remotePath, $staging);

            Log::channel('yak')->info('Artifacts collected from sandbox', [
                'task_id' => $task->id,
                'container' => $containerName,
                'local_dir' => $localDir,
            ]);
        } catch (SandboxServerUnreachable $unreachable) {
            // The files are still in the sandbox. The caller collects them when the server is back.
            throw $unreachable;
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('Failed to collect artifacts from sandbox', [
                'task_id' => $task->id,
                'container' => $containerName,
                'error' => $e->getMessage(),
            ]);

            if ($isStrict) {
                throw $e;
            }
        } finally {
            $pulled = $staging . '/.yak-artifacts';
            self::removeLinks($pulled);

            if (is_dir($pulled)) {
                rename($pulled, $staleDir);
            }

            File::deleteDirectory($staging);
        }
    }

    /**
     * The agent writes the folder, so a link in it can point anywhere on this host, and whatever reads, moves or
     * deletes the collected files would follow it there. No link is kept, the folder itself included.
     */
    private static function removeLinks(string $path): void
    {
        if (is_link($path)) {
            unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

        foreach (iterator_to_array($files) as $file) {
            if ($file->isLink()) {
                unlink($file->getPathname());
            }
        }
    }
}
