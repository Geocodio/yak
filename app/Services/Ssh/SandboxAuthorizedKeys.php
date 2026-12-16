<?php

namespace App\Services\Ssh;

use App\Enums\ThreadSandboxState;
use App\Exceptions\ShellNotReady;
use App\Jobs\PrepareShellUserJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Keeps the `dev` user's ~/.ssh/authorized_keys equal to the drivers' keys plus the short-lived terminal keys (see
 * {@see SandboxShellUser}). The file is the only way into the sandbox, so it never holds a key of someone who cannot drive the thread.
 */
class SandboxAuthorizedKeys
{
    private const INDEX_KEY = 'ssh:ephemeral:threads';

    private const REMEMBER_SECONDS = 86400;

    public function __construct(
        private SandboxManager $sandboxes,
        private SshAccess $access,
        private SshKeyDirectory $directory,
    ) {}

    /**
     * @param  array<string, array{line: string, expires_at: int, user_id?: ?int}>|null  $entries  the terminal keys to grant; the stored ones when null
     */
    public function sync(Thread $thread, ?array $entries = null): void
    {
        $lines = [];

        foreach ($this->access->drivers($thread) as $driver) {
            foreach ($this->directory->keysFor($driver) as $key) {
                $lines[] = 'restrict,pty ' . $key->line();
            }
        }

        foreach ($this->liveEphemeral($thread, $entries ?? $this->entries($thread)) as $line) {
            $lines[] = 'restrict,pty ' . $line;
        }

        $result = $this->sandboxes->exec(
            $thread,
            SandboxShellUser::keysCommand(),
            implode("\n", array_unique($lines)) . "\n",
        );

        if ($result->exitCode() === SandboxShellUser::NOT_READY) {
            // A sandbox that was running before shells moved to `dev`: the job prepares it (and removes any key it holds), and the next open works.
            Cache::forget(SandboxShellUser::readyCacheKey($thread));
            PrepareShellUserJob::dispatch($thread->id);

            throw new ShellNotReady;
        }

        if ($result->failed()) {
            throw new RuntimeException('Writing authorized_keys failed: ' . trim($result->errorOutput()));
        }

        Cache::put(SandboxShellUser::readyCacheKey($thread), true, SandboxShellUser::READY_SECONDS);
    }

    /**
     * Stores a short-lived key with the id of the person it was issued to. A sync keeps the key only while that
     * person can still drive the thread. A key stored without a user id is kept until it expires.
     */
    public function addEphemeral(Thread $thread, SshPublicKey $key, int $ttlSeconds, ?int $userId = null): void
    {
        $entries = $this->entries($thread);
        $entries[$key->fingerprint] = ['line' => $key->line(), 'expires_at' => now()->getTimestamp() + $ttlSeconds, 'user_id' => $userId];

        $this->sync($thread, $entries);
        $this->remember($thread, $entries);
    }

    public function removeEphemeral(Thread $thread, string $fingerprint): void
    {
        $entries = $this->entries($thread);
        unset($entries[$fingerprint]);

        $this->sync($thread, $entries);
        $this->remember($thread, $entries);
    }

    /**
     * Drops expired terminal keys and rewrites the file of every running sandbox that held one.
     */
    public function sweep(): void
    {
        foreach (array_keys(Cache::get(self::INDEX_KEY, [])) as $threadId) {
            try {
                $this->sweepThread((int) $threadId);
            } catch (\Throwable $exception) {
                // One sandbox that cannot be written to must not stop the revocation for the others; the next sweep tries again.
                report($exception);
            }
        }
    }

    private function sweepThread(int $threadId): void
    {
        $thread = Thread::withoutGlobalScopes()->find($threadId);

        if ($thread === null) {
            $this->forget($threadId);

            return;
        }

        $entries = $this->entries($thread);
        $live = array_filter($entries, fn (array $entry): bool => $entry['expires_at'] > now()->getTimestamp());

        if (count($live) === count($entries)) {
            return;
        }

        if ($thread->sandbox_state === ThreadSandboxState::Running) {
            $this->sync($thread, $live);
        }

        $this->remember($thread, $live);
    }

    /**
     * @param  array<string, array{line: string, expires_at: int, user_id?: ?int}>  $entries
     * @return list<string>
     */
    private function liveEphemeral(Thread $thread, array $entries): array
    {
        $drivers = [];

        return array_values(array_map(
            fn (array $entry): string => $entry['line'],
            array_filter($entries, function (array $entry) use ($thread, &$drivers): bool {
                if ($entry['expires_at'] <= now()->getTimestamp()) {
                    return false;
                }

                $userId = $entry['user_id'] ?? null;

                return $userId === null
                    || ($drivers[$userId] ??= $this->canStillDrive((int) $userId, $thread));
            }),
        ));
    }

    private function canStillDrive(int $userId, Thread $thread): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && app(ThreadAccess::class)->canDrive($user, $thread);
    }

    /**
     * @return array<string, array{line: string, expires_at: int, user_id?: ?int}>
     */
    private function entries(Thread $thread): array
    {
        return Cache::get("ssh:ephemeral:{$thread->id}", []);
    }

    /**
     * @param  array<string, array{line: string, expires_at: int, user_id?: ?int}>  $entries
     */
    private function remember(Thread $thread, array $entries): void
    {
        $index = Cache::get(self::INDEX_KEY, []);

        if ($entries === []) {
            Cache::forget("ssh:ephemeral:{$thread->id}");
            unset($index[$thread->id]);
        } else {
            Cache::put("ssh:ephemeral:{$thread->id}", $entries, self::REMEMBER_SECONDS);
            $index[$thread->id] = true;
        }

        Cache::put(self::INDEX_KEY, $index, self::REMEMBER_SECONDS * 30);
    }

    private function forget(int $threadId): void
    {
        $index = Cache::get(self::INDEX_KEY, []);
        unset($index[$threadId]);

        Cache::forget("ssh:ephemeral:{$threadId}");
        Cache::put(self::INDEX_KEY, $index, self::REMEMBER_SECONDS * 30);
    }
}
