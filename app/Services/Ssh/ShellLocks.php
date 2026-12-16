<?php

namespace App\Services\Ssh;

use App\Enums\ThreadSandboxState;
use App\Exceptions\InvalidSandboxTransition;
use App\Jobs\Threads\EngageShellLocksJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * While a person's turn carries their GitHub token, no one else's shell may run in the sandbox. A teammate's shell is
 * warned, then a web terminal is frozen and a CLI session is ended. The person's own shells are never touched. The
 * state per sandbox is `{person_id, deadline, engaged}`: `deadline` is when the warning ends, `engaged` is set once
 * the shells are frozen or gone, and only then may the token be written.
 */
class ShellLocks
{
    private const INDEX_KEY = 'shell-locks:threads';

    private const REMEMBER_SECONDS = 43200;

    public function __construct(private SandboxManager $sandboxes, private SshAccess $access) {}

    public static function warningSeconds(): int
    {
        return max(0, (int) config('yak.ssh.shell_lock_warning_seconds'));
    }

    /**
     * Whether the person of the running turn may have the token in this sandbox now: no one else has a shell, or
     * every other shell is frozen or ended. The first call that finds a shell warns it and starts the countdown, and
     * a queued job calls again when it ends.
     */
    public function engage(Thread $thread): bool
    {
        $holder = $this->holder($thread);
        $person = $this->access->turnPerson($holder);

        if ($person === null || $holder->sandbox_state !== ThreadSandboxState::Running) {
            return true;
        }

        $state = $this->state($holder);

        if ($state !== null && $state['person_id'] === $person->id && $state['engaged']) {
            return true;
        }

        try {
            $shells = $this->shells($holder);
        } catch (InvalidSandboxTransition) {
            // A sandbox that is gone holds no shell.
            return true;
        }

        // Shells the person left frozen during an earlier turn of someone else open again.
        foreach ($shells as $shell) {
            if ($shell['userId'] === $person->id && $shell['frozen']) {
                $this->helper($holder, 'thaw', $shell['name']);
            }
        }

        $others = array_values(array_filter($shells, fn (array $shell): bool => $shell['userId'] !== $person->id));
        $live = array_values(array_filter($others, fn (array $shell): bool => ! $shell['frozen']));

        if ($live === []) {
            if ($others !== [] || $state !== null) {
                $this->remember($holder, ['person_id' => $person->id, 'deadline' => null, 'engaged' => true]);
            }

            return true;
        }

        if ($state === null || $state['person_id'] !== $person->id || $state['deadline'] === null) {
            $this->warn($holder, $person, $live);
            $this->remember($holder, ['person_id' => $person->id, 'deadline' => now()->getTimestamp() + self::warningSeconds(), 'engaged' => false]);
            EngageShellLocksJob::dispatch($holder->id)->delay(now()->addSeconds(self::warningSeconds() + 1));

            return false;
        }

        if (now()->getTimestamp() < $state['deadline']) {
            return false;
        }

        foreach ($live as $shell) {
            $this->helper($holder, $shell['kind'] === 'web' ? 'freeze' : 'kill', $shell['name']);
        }

        $this->remember($holder, ['person_id' => $person->id, 'deadline' => null, 'engaged' => true]);

        return true;
    }

    /**
     * Opens the frozen shells once the turn that locked them is over and no GitHub token of a person is left in the
     * sandbox. Throws while the tokens are still live, so the queue tries again. A paused sandbox keeps its frozen
     * shells until it runs again.
     */
    public function release(Thread $thread): void
    {
        $holder = $this->holder($thread);
        $state = $this->state($holder);

        if ($state === null || $this->access->turnPerson($holder)?->id === $state['person_id']) {
            return;
        }

        if ($holder->sandbox_state === ThreadSandboxState::Paused) {
            return;
        }

        if ($holder->sandbox_state === ThreadSandboxState::Running) {
            if (app(ThreadGitHubCredentials::class)->holdsPersonTokens($holder)) {
                throw new RuntimeException('A GitHub user token of the sandbox is still live, so its shells stay frozen');
            }

            $this->helper($holder, 'thaw-all');
        }

        $this->forget($holder);
    }

    /** Whether a shell open now belongs to a lock in progress, so the terminal check lets it live. */
    public function holdsShellOf(Thread $thread, User $user): bool
    {
        $holder = $this->holder($thread);
        $state = $this->state($holder);

        return $state !== null && $state['person_id'] !== $user->id && $state['person_id'] === $this->access->turnPerson($holder)?->id;
    }

    /**
     * What the terminal shows a teammate of the person whose turn runs: the countdown or the pause. Reads local state.
     *
     * @return array{person: string, state: 'warning'|'paused', until: ?string}|null
     */
    public function statusFor(Thread $thread, ?User $viewer): ?array
    {
        $holder = $this->holder($thread);
        $state = $this->state($holder);
        $person = $state === null ? null : $this->access->turnPerson($holder);

        if ($state === null || $person === null || $person->id !== $state['person_id'] || $person->id === $viewer?->id) {
            return null;
        }

        return [
            'person' => $person->name,
            'state' => $state['engaged'] ? 'paused' : 'warning',
            'until' => $state['deadline'] === null ? null : now()->setTimestamp($state['deadline'])->toIso8601String(),
        ];
    }

    /** @return list<int> sandboxes that hold a lock */
    public static function lockedThreadIds(): array
    {
        return array_map('intval', array_keys(Cache::get(self::INDEX_KEY, [])));
    }

    /**
     * @param  list<array{name: string, kind: string, userId: ?int, frozen: bool, tty: string}>  $shells
     */
    private function warn(Thread $holder, User $person, array $shells): void
    {
        $seconds = self::warningSeconds();
        $text = "\r\n{$person->name} sent a message, and Yak will use {$person->name}'s GitHub account\r\nfor that turn. This SSH session closes in {$seconds} seconds.\r\nUse the terminal in Yak to keep a shell that pauses instead.\r\n";

        // A web terminal shows its own countdown; only the sessions that end get the text.
        foreach ($shells as $shell) {
            if ($shell['kind'] !== 'web') {
                $this->helper($holder, 'warn', $shell['name'], $shell['tty'], stdin: $text);
            }
        }

        ThreadShowChanged::publish($holder->id);
    }

    /**
     * @return list<array{name: string, kind: string, userId: ?int, frozen: bool, tty: string}>
     */
    private function shells(Thread $holder): array
    {
        // The scripts are installed first, so a sandbox that never synced its keys can be listed too.
        $result = $this->exec($holder, ['sh', '-c', ShellLockScripts::installCommand() . ' && sudo -n ' . ShellLockScripts::HELPER_PATH . ' list']);
        $shells = [];

        foreach (preg_split('/\R/', trim($result)) ?: [] as $line) {
            $parts = explode(' ', trim($line));

            if (count($parts) < 2) {
                continue;
            }

            $segments = explode('-', $parts[0]);
            $isLegacy = $segments[0] === 'legacy';
            $shells[] = [
                'name' => $parts[0],
                'kind' => $isLegacy ? 'cli' : $segments[1],
                'userId' => $isLegacy || $segments[0] === '0' ? null : (int) $segments[0],
                'frozen' => $parts[1] === '1',
                'tty' => $parts[2] ?? '',
            ];
        }

        return $shells;
    }

    private function helper(Thread $holder, string ...$arguments): string
    {
        $stdin = null;

        if (isset($arguments['stdin'])) {
            $stdin = $arguments['stdin'];
            unset($arguments['stdin']);
        }

        return $this->exec($holder, ['sudo', '-n', ShellLockScripts::HELPER_PATH, ...array_values($arguments)], $stdin);
    }

    /**
     * @param  list<string>  $command
     */
    private function exec(Thread $holder, array $command, ?string $stdin = null): string
    {
        $result = $this->sandboxes->exec($holder, $command, $stdin, [], 20);

        if ($result->failed()) {
            throw new RuntimeException('A sandbox shell command failed: ' . trim($result->errorOutput()));
        }

        return $result->output();
    }

    private function holder(Thread $thread): Thread
    {
        return $thread->sharesParentSandbox() ? Thread::withoutGlobalScopes()->findOrFail($thread->parent_thread_id) : $thread;
    }

    /**
     * @return array{person_id: int, deadline: ?int, engaged: bool}|null
     */
    private function state(Thread $holder): ?array
    {
        return Cache::get("shell-lock:{$holder->id}");
    }

    /**
     * @param  array{person_id: int, deadline: ?int, engaged: bool}  $state
     */
    private function remember(Thread $holder, array $state): void
    {
        Cache::put("shell-lock:{$holder->id}", $state, self::REMEMBER_SECONDS);
        Cache::put(self::INDEX_KEY, [$holder->id => true] + Cache::get(self::INDEX_KEY, []), self::REMEMBER_SECONDS);
        ThreadShowChanged::publish($holder->id);
    }

    private function forget(Thread $holder): void
    {
        Cache::forget("shell-lock:{$holder->id}");
        $index = Cache::get(self::INDEX_KEY, []);
        unset($index[$holder->id]);
        Cache::put(self::INDEX_KEY, $index, self::REMEMBER_SECONDS);
        ThreadShowChanged::publish($holder->id);
    }
}
