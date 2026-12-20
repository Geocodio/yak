<?php

namespace App\Services\Automations;

use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use RuntimeException;

/**
 * The memory of an automation as a plain file in a run's sandbox: written before the turn starts, read back when
 * the run ends. It lives in the sandbox user's home, outside the git checkout, so it never lands in a commit.
 */
class AutomationMemoryFile
{
    public const MAX_CHARACTERS = 8000;

    private const DIRECTORY = '/home/yak/automation-memory';

    public function __construct(private readonly SandboxManager $sandboxes) {}

    /**
     * One file per repository; the slug is flattened so no value can leave the directory.
     */
    public function path(string $repositorySlug): string
    {
        return self::DIRECTORY . '/' . trim((string) preg_replace('/[^a-zA-Z0-9._-]+/', '__', $repositorySlug), '._') . '.md';
    }

    /**
     * @throws RuntimeException when the sandbox cannot take the file, so the turn does not start without its memory
     */
    public function seed(Thread $thread, string $repositorySlug, string $content): void
    {
        $path = $this->path($repositorySlug);
        $result = $this->sandboxes->exec($thread, ['bash', '-c', 'mkdir -p ' . escapeshellarg(self::DIRECTORY) . ' && cat > ' . escapeshellarg($path)], stdin: $content);

        if (! $result->successful()) {
            throw new RuntimeException("Seeding the memory into the sandbox of thread {$thread->id} failed: " . $result->errorOutput());
        }

        $this->sandboxes->exec($thread, ['bash', '-c', 'chown -R yak:yak ' . escapeshellarg(self::DIRECTORY)]);
    }

    /**
     * The file as the agent left it, or null when it cannot be read (sandbox gone, file deleted): the caller then
     * keeps the last saved version. Reads four bytes per allowed character plus one, so a longer file is seen as too long.
     */
    public function read(Thread $thread, string $repositorySlug, ?int $timeout = null): ?string
    {
        // pipefail: a missing file fails the read instead of reading as empty.
        $command = 'set -o pipefail; tail -c +1 ' . escapeshellarg($this->path($repositorySlug)) . ' | head -c ' . (self::MAX_CHARACTERS * 4 + 1);
        $result = $this->sandboxes->exec($thread, ['bash', '-c', $command], timeout: $timeout);

        return $result->successful() ? $result->output() : null;
    }

    public function isTooLong(string $content): bool
    {
        return mb_strlen($content) > self::MAX_CHARACTERS;
    }
}
