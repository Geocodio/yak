<?php

namespace App\Services\SessionStore;

use App\Models\SessionFile;
use App\Models\Thread;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Copies a thread's session files between its sandbox and the session store.
 */
class SessionSync
{
    private const TAIL_BYTES = 256;

    private const QUIET_ROUNDS = 20;

    private const QUIET_MILLISECONDS = 500;

    private const CHUNK_BYTES = 1048576;

    private const MAX_CHUNK_BYTES = 67108864;

    private const WORKSPACE_PATH = '/workspace';

    public function __construct(
        private readonly SandboxManager $sandboxes,
        private readonly SessionStore $store,
    ) {}

    /**
     * Uploads the bytes the store has not seen yet for every session file in
     * the sandbox, then checkpoints each append-only file. Waits first until
     * the files stop growing.
     */
    public function syncFromSandbox(Thread $thread): void
    {
        $directory = $this->projectDirectory($thread);
        $sizes = $this->waitUntilQuiet($thread, $directory);
        $appended = [];

        foreach ($sizes as $relativePath => $size) {
            $sessionId = $this->sessionIdOf($relativePath);

            if (! $this->store->isValidPath($sessionId, $relativePath)) {
                continue;
            }

            switch ($this->store->modeFor($relativePath)) {
                case 'append':
                    $this->uploadAppended($thread, $directory, $sessionId, $relativePath, $size);
                    $appended[$relativePath] = $sessionId;
                    break;
                case 'whole':
                    $this->store->putWhole($thread, $sessionId, $relativePath, $this->readInChunks($thread, "{$directory}/{$relativePath}", $size));
                    break;
                case 'immutable':
                    $this->uploadImmutable($thread, $directory, $sessionId, $relativePath, $size);
                    break;
            }
        }

        foreach ($appended as $relativePath => $sessionId) {
            $this->checkpointMatches($thread, $sessionId, $relativePath);
        }
    }

    /**
     * True only when the sandbox file's sha256 is readable and equals the
     * stored file, which the store then records as checkpointed.
     */
    public function checkpointMatches(Thread $thread, string $sessionId, string $relativePath): bool
    {
        $directory = $this->projectDirectory($thread);
        $result = $this->sandboxes->exec($thread, ['bash', '-c', 'sha256sum ' . escapeshellarg("{$directory}/{$relativePath}")]);
        $hash = strtok(trim($result->output()), ' ');

        return $result->successful() && $hash !== false && $this->store->checkpoint($thread, $sessionId, $relativePath, $hash);
    }

    /**
     * Writes every stored session file of the thread into the sandbox's
     * claude config dir, owned by the sandbox user.
     */
    public function restoreIntoSandbox(Thread $thread): void
    {
        $files = SessionFile::query()->where('thread_id', $thread->id)->get();

        if ($files->isEmpty()) {
            return;
        }

        $directory = $this->projectDirectory($thread);

        foreach ($files as $file) {
            $path = "{$directory}/{$file->rel_path}";
            $redirect = ' > ';

            foreach ($this->store->readChunks($thread, $file->session_id, $file->rel_path) as $chunk) {
                $result = $this->sandboxes->exec(
                    $thread,
                    ['bash', '-c', 'mkdir -p ' . escapeshellarg(dirname($path)) . ' && cat' . $redirect . escapeshellarg($path)],
                    stdin: $chunk,
                );

                if (! $result->successful()) {
                    throw new RuntimeException("Restoring {$file->rel_path} into the sandbox of thread {$thread->id} failed: " . $result->errorOutput());
                }

                $redirect = ' >> ';
            }
        }

        $this->sandboxes->exec($thread, ['bash', '-c', 'chown -R yak:yak ' . escapeshellarg($thread->claude_config_dir . '/projects')]);
    }

    /**
     * Imports the host transcript of a pre-thread task once. Returns false
     * when there is none, so the caller's stale-session fallback applies.
     */
    public function seedFromLegacyTranscript(Thread $thread, string $sessionId): bool
    {
        $relativePath = "{$sessionId}.jsonl";
        $path = rtrim((string) config('yak.sandbox.session_transcript_path'), '/') . '/' . $relativePath;

        if (! $this->store->isValidPath($sessionId, $relativePath) || ! is_file($path)) {
            return false;
        }

        if ($this->store->length($thread, $sessionId, $relativePath) > 0) {
            return true;
        }

        $content = File::get($path);

        return $this->store->append($thread, $sessionId, $relativePath, 0, $content, hash('sha256', $content), hash('sha256', ''))->status === 200;
    }

    /**
     * @return array<string, int> size by path relative to the project directory
     */
    private function waitUntilQuiet(Thread $thread, string $directory): array
    {
        $sizes = $this->listSizes($thread, $directory);

        for ($round = 0; $round < self::QUIET_ROUNDS; $round++) {
            Sleep::for(self::QUIET_MILLISECONDS)->milliseconds();
            $next = $this->listSizes($thread, $directory);

            if ($next === $sizes) {
                break;
            }

            $sizes = $next;
        }

        return $sizes;
    }

    /**
     * @return array<string, int>
     */
    private function listSizes(Thread $thread, string $directory): array
    {
        $result = $this->sandboxes->exec($thread, ['bash', '-lc', 'test -d ' . escapeshellarg($directory) . ' || exit 0; find ' . escapeshellarg($directory) . " -type f -printf '%s %P\\n' 2>/dev/null"]);

        // A folder that is not there yet succeeds. Taken for no files, a failure would let the sandbox go with the only copy.
        if ($result->failed() && trim($result->output()) === '') {
            throw new RuntimeException("Listing the session files in the sandbox of thread {$thread->id} failed.");
        }

        $sizes = [];

        foreach (explode("\n", trim($result->output())) as $line) {
            if (preg_match('/^(\d+) (.+)$/', $line, $matches) === 1) {
                $sizes[$matches[2]] = (int) $matches[1];
            }
        }

        ksort($sizes);

        return $sizes;
    }

    private function uploadAppended(Thread $thread, string $directory, string $sessionId, string $relativePath, int $size): void
    {
        $path = "{$directory}/{$relativePath}";
        $chunkBytes = self::CHUNK_BYTES;
        $conflicts = 0;

        while (true) {
            $stored = $this->store->length($thread, $sessionId, $relativePath);

            if ($size <= $stored) {
                return;
            }

            $tailStart = max(0, $stored - self::TAIL_BYTES);
            $tailLength = $stored - $tailStart;
            $bytes = $this->readFrom($thread, $path, $tailStart, $tailLength + $chunkBytes);

            if (strlen($bytes) <= $tailLength) {
                return;
            }

            $tail = substr($bytes, 0, $tailLength);
            $chunk = substr($bytes, $tailLength);
            $outcome = $this->store->append($thread, $sessionId, $relativePath, $stored, $chunk, hash('sha256', $chunk), hash('sha256', $tail));

            if ($outcome->status === 200 && $outcome->length > $stored) {
                continue;
            }

            if ($outcome->status === 200) {
                // No complete line in the chunk: a half-written last line waits for the next
                // sync, an oversized line gets a bigger read up to the cap.
                if (strlen($chunk) < $chunkBytes || $chunkBytes >= self::MAX_CHUNK_BYTES) {
                    return;
                }
                $chunkBytes *= 2;

                continue;
            }

            if (++$conflicts >= 2) {
                break;
            }
        }

        Log::channel('yak')->warning('Session file upload kept conflicting with the store', ['thread_id' => $thread->id, 'rel_path' => $relativePath]);
    }

    private function uploadImmutable(Thread $thread, string $directory, string $sessionId, string $relativePath, int $size): void
    {
        $known = SessionFile::query()
            ->where(['thread_id' => $thread->id, 'session_id' => $sessionId, 'rel_path' => $relativePath])
            ->whereHas('segments')
            ->exists();

        if (! $known) {
            $this->store->putImmutable($thread, $sessionId, $relativePath, $this->readInChunks($thread, "{$directory}/{$relativePath}", $size));
        }
    }

    /**
     * Yields a sandbox file one chunk at a time so a large file never sits in memory whole.
     *
     * @return \Generator<int, string>
     */
    private function readInChunks(Thread $thread, string $path, int $size): \Generator
    {
        $offset = 0;

        do {
            $chunk = $this->readFrom($thread, $path, $offset, self::CHUNK_BYTES);
            $offset += self::CHUNK_BYTES;

            yield $chunk;
        } while ($offset < $size);
    }

    /**
     * Reads a sandbox file from a zero-based byte offset, at most $length bytes.
     */
    private function readFrom(Thread $thread, string $path, int $offset, int $length): string
    {
        $command = 'tail -c +' . ($offset + 1) . ' ' . escapeshellarg($path) . ' | head -c ' . $length;
        $result = $this->sandboxes->exec($thread, ['bash', '-c', $command]);

        if (! $result->successful()) {
            throw new RuntimeException("Reading {$path} from the sandbox of thread {$thread->id} failed: " . $result->errorOutput());
        }

        return $result->output();
    }

    private function projectDirectory(Thread $thread): string
    {
        $runnerCwd = $thread->sharesParentSandbox() ? ResearchChildRunner::worktreePath($thread) : self::WORKSPACE_PATH;

        return $thread->claude_config_dir . '/projects/' . preg_replace('/[^a-zA-Z0-9]/', '-', $runnerCwd);
    }

    private function sessionIdOf(string $relativePath): string
    {
        if (str_starts_with($relativePath, 'memory/')) {
            return SessionStore::MEMORY_SESSION_ID;
        }

        return explode('/', preg_replace('/\.jsonl$/', '', $relativePath) ?? $relativePath)[0];
    }
}
