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
 * Keeps each person's key file in the sandbox equal to their keys plus their short-lived terminal keys, under the
 * person's own shell user (see {@see SandboxShellUser}). The files are the only way into the sandbox, so they never
 * hold a key of someone who cannot drive the thread. A person's own keys may forward their SSH agent (`yak ssh -A`);
 * the terminal keys, held by Yak's bridge, never do.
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

    /** How many times a sync moves people off names the sandbox already has before it gives up until the next sync. */
    private const RENAME_ROUNDS = 3;

    /**
     * Writes the keys. When the sandbox already has a user of its own by a person's name, that person moves to the
     * next free name (`app` to `app-2`) and the keys are written again, so their key still reaches a user of theirs.
     *
     * @param  array<string, array{line: string, expires_at: int, user_id?: ?int}>|null  $entries  the terminal keys to grant; the stored ones when null
     * @return list<int> the people whose own keys were written
     */
    public function sync(Thread $thread, ?array $entries = null): array
    {
        $written = [];

        for ($round = 1; ; $round++) {
            [$taken, $userIds] = $this->write($thread, $entries);
            $written = array_values(array_unique([...$written, ...$userIds]));

            if ($taken === [] || $round > self::RENAME_ROUNDS) {
                return $written;
            }

            foreach ($taken as $name) {
                SandboxShellUser::moveOffTakenName($name);
            }
        }
    }

    /**
     * @param  array<string, array{line: string, expires_at: int, user_id?: ?int}>|null  $entries
     * @return array{0: list<string>, 1: list<int>} the names the sandbox already has for users of its own, and the people whose own keys were sent
     */
    private function write(Thread $thread, ?array $entries): array
    {
        $lines = [];
        $userIds = [];

        foreach ($this->access->drivers($thread) as $driver) {
            foreach ($this->directory->keysFor($driver) as $key) {
                $lines[] = SandboxShellUser::nameFor($driver) . ' restrict,pty,agent-forwarding ' . $key->line();
                $userIds[] = (int) $driver->id;
            }
        }

        foreach ($this->liveEphemeral($thread, $entries ?? $this->entries($thread)) as [$userId, $line]) {
            $lines[] = SandboxShellUser::nameFor($userId) . ' restrict,pty ' . $line;
        }

        $result = $this->sandboxes->exec(
            $thread,
            SandboxShellUser::keysCommand(),
            implode("\n", array_unique($lines)) . "\n",
        );

        if ($result->exitCode() === SandboxShellUser::NOT_READY) {
            // A sandbox that was running before shells moved to a user per person: the job prepares it (and removes any key it holds), and the next open works.
            Cache::forget(SandboxShellUser::readyCacheKey($thread));
            PrepareShellUserJob::dispatch($thread->id);

            throw new ShellNotReady;
        }

        if ($result->failed()) {
            throw new RuntimeException('Writing authorized_keys failed: ' . trim($result->errorOutput()));
        }

        Cache::put(SandboxShellUser::readyCacheKey($thread), true, SandboxShellUser::READY_SECONDS);

        preg_match_all('/^taken ([a-z][a-z0-9_-]{0,31})$/m', $result->output(), $matches);

        return [array_values(array_unique($matches[1])), array_values(array_unique($userIds))];
    }

    /**
     * Stores a short-lived key with the id of the person it was issued to. A sync keeps the key only while that
     * person can still drive the thread, and writes it for that person's shell user.
     */
    public function addEphemeral(Thread $thread, SshPublicKey $key, int $ttlSeconds, int $userId): void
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
     * The live terminal keys with the person each belongs to. A key stored without a person has no shell user to go to.
     *
     * @param  array<string, array{line: string, expires_at: int, user_id?: ?int}>  $entries
     * @return list<array{0: int, 1: string}>
     */
    private function liveEphemeral(Thread $thread, array $entries): array
    {
        $drivers = [];
        $live = [];

        foreach ($entries as $entry) {
            $userId = $entry['user_id'] ?? null;

            if ($userId === null || $entry['expires_at'] <= now()->getTimestamp()) {
                continue;
            }

            if ($drivers[$userId] ??= $this->canStillDrive($userId, $thread)) {
                $live[] = [$userId, $entry['line']];
            }
        }

        return $live;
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
