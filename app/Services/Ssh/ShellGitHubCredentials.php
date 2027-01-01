<?php

namespace App\Services\Ssh;

use App\Channels\GitHub\GitHubUserTokens;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ShellUserMissing;
use App\Jobs\PlaceShellGitHubTokenJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ThreadGhIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Gives a person's own shell user in a sandbox (see {@see SandboxShellUser}) their git name and email and, while they
 * have a shell open there, their own GitHub App user token: git over HTTPS and `gh` then act as that person. The token
 * file lives in the person's owner-only home, so a teammate's shell cannot read it; the agent (sudo) could, which is
 * why the token leaves once the person's last shell in the sandbox has closed and is then ended at GitHub, like the
 * token of a person's turn (see ThreadGitHubCredentials).
 *
 * A thread under public repo limits never gets a token: outside text drives its agent.
 * Token values travel on stdin only and never appear in a command line.
 */
class ShellGitHubCredentials
{
    /** The person's token, relative to their home. */
    public const TOKEN_FILE = '.config/yak/gh-token';

    /** Hands the token file to git for github.com; with no file git asks as usual. */
    public const CREDENTIAL_HELPER = '!f() { [ "$1" = get ] && [ -r "$HOME/.config/yak/gh-token" ] || exit 0; echo username=x-access-token; echo "password=$(cat "$HOME/.config/yak/gh-token")"; }; f';

    /** The exit code of a write when the person's shell user does not exist yet. */
    public const NO_USER = 41;

    /** The exit code of a check when the person has no shell open in the sandbox any more. */
    public const NO_SHELL = 3;

    /** A shell is still connecting this long after its token was placed, so the sweep leaves it alone. */
    private const GRACE_SECONDS = 120;

    /** A token placed in a shell is rewritten when it ends within this many seconds. */
    private const RENEW_BEFORE_SECONDS = 900;

    private const INDEX_KEY = 'shell-gh-tokens';

    public function __construct(private SandboxManager $sandboxes, private GitHubUserTokens $tokens) {}

    /**
     * Writes the person's git identity and, when they may have one here, their token into their shell user, and
     * remembers that the sandbox holds it. Throws {@see ShellUserMissing} when the person's shell user is not there yet.
     */
    public function place(User $user, Thread $thread): void
    {
        Cache::lock("shell-gh-token:{$thread->id}:{$user->id}", 60)->block(30, function () use ($user, $thread): void {
            $token = $this->tokenFor($user, $thread);
            $result = $this->sandboxes->exec($thread, self::asRoot(self::writeScript($user)), $token ?? '');

            if ($result->exitCode() === self::NO_USER || $result->exitCode() === SandboxShellUser::NOT_READY) {
                throw new ShellUserMissing;
            }

            if ($result->failed()) {
                throw new RuntimeException('Writing the shell GitHub token failed: ' . trim($result->errorOutput()));
            }

            $key = "{$thread->id}:{$user->id}";
            $earlier = $this->entries()[$key]['token'] ?? null;

            // A token that no longer goes in (the person unlinked GitHub, or the thread came under public repo limits) ends at GitHub.
            if ($token === null && $earlier !== null) {
                $this->tokens->rotateIfStill($user, Crypt::decryptString($earlier));
            }

            $this->remember($key, [
                'thread_id' => $thread->id,
                'user_id' => $user->id,
                'token' => $token === null ? null : Crypt::encryptString($token),
                'placed_at' => now()->getTimestamp(),
            ]);
        });
    }

    /**
     * Checks every sandbox that holds a person's token. A person who still has a shell open keeps it, renewed when it
     * is about to end; once they have none, the file goes and the token ends at GitHub.
     */
    public function sweep(): void
    {
        foreach ($this->entries() as $key => $entry) {
            try {
                $this->sweepEntry($key, $entry);
            } catch (Throwable $exception) {
                // One sandbox that cannot be reached must not keep the others' tokens alive; the next sweep tries again.
                report($exception);
            }
        }
    }

    /**
     * The threads where a person's token sits in a shell, for a refresh that has to reach them.
     *
     * @return list<int>
     */
    public function threadsHoldingTokenOf(int $userId): array
    {
        return array_values(array_map(
            fn (array $entry): int => $entry['thread_id'],
            array_filter($this->entries(), fn (array $entry): bool => $entry['user_id'] === $userId && $entry['token'] !== null),
        ));
    }

    /**
     * The tokens in the shells of these threads, for a caller that ends them.
     *
     * @param  list<int>  $threadIds
     * @return array<string, int> the person of each token, by its encrypted value
     */
    public function tokensOf(array $threadIds): array
    {
        return array_column(array_filter($this->entries(), fn (array $entry): bool => $entry['token'] !== null && in_array($entry['thread_id'], $threadIds, true)), 'user_id', 'token');
    }

    /** @param  list<int>  $threadIds  threads whose sandbox was given up, so a shell of the next one starts anew */
    public function forgetShellsOf(array $threadIds): void
    {
        foreach ($this->entries() as $key => $entry) {
            if (in_array($entry['thread_id'], $threadIds, true)) {
                $this->forget($key);
            }
        }
    }

    /**
     * @param  array{thread_id: int, user_id: int, token: ?string, placed_at: int}  $entry
     */
    private function sweepEntry(string $key, array $entry): void
    {
        if ($entry['placed_at'] > now()->getTimestamp() - self::GRACE_SECONDS) {
            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($entry['thread_id']);
        $user = User::query()->find($entry['user_id']);

        if ($thread === null || $user === null) {
            $this->retire($key, $entry, $user);

            return;
        }

        if (! $thread->isOpen() || $thread->sandbox_state !== ThreadSandboxState::Running) {
            // A sandbox that is not running has no shell; the token in its file ends at GitHub below.
            $this->retire($key, $entry, $user);

            return;
        }

        $result = $this->sandboxes->exec($thread, self::asRoot(self::checkScript($user)));

        if ($result->exitCode() === self::NO_SHELL) {
            $this->retire($key, $entry, $user);

            return;
        }

        if ($result->failed()) {
            throw new RuntimeException('Checking the shells of a person failed: ' . trim($result->errorOutput()));
        }

        if ($entry['token'] !== null && $this->needsRenewal($user, Crypt::decryptString($entry['token']))) {
            PlaceShellGitHubTokenJob::dispatch($thread->id, $user->id);
        }
    }

    private function needsRenewal(User $user, #[\SensitiveParameter] string $placed): bool
    {
        return $user->github_access_token !== $placed
            || ($user->github_access_token_expires_at !== null && $user->github_access_token_expires_at->isBefore(now()->addSeconds(self::RENEW_BEFORE_SECONDS)));
    }

    /**
     * Forgets the entry and ends its token at GitHub, unless another shell or a turn of the same person still carries
     * it: that one ends it when it is done. A token GitHub has not confirmed ended keeps the entry for the next sweep.
     *
     * @param  array{thread_id: int, user_id: int, token: ?string, placed_at: int}  $entry
     */
    private function retire(string $key, array $entry, ?User $user): void
    {
        $token = $entry['token'] === null ? null : Crypt::decryptString($entry['token']);

        if ($token !== null && $user !== null && ! $this->isStillCarried($key, $user, $token) && ! $this->tokens->rotateIfStill($user, $token)) {
            Log::warning('Ending the GitHub token of a closed shell failed', ['thread' => $entry['thread_id'], 'user' => $entry['user_id']]);

            return;
        }

        $this->forget($key);
    }

    private function isStillCarried(string $key, User $user, #[\SensitiveParameter] string $token): bool
    {
        foreach ($this->entries() as $otherKey => $entry) {
            if ($otherKey !== $key && $entry['user_id'] === $user->id && $entry['token'] !== null && Crypt::decryptString($entry['token']) === $token) {
                return true;
            }
        }

        return Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running)
            ->get()
            ->contains(fn (Thread $thread): bool => $thread->isOpen() && ThreadGhIdentity::for($thread)->key() === "person:{$user->id}");
    }

    /** A person with a linked GitHub account that can be rotated gets their token, except in a thread under public repo limits. */
    private function tokenFor(User $user, Thread $thread): ?string
    {
        if (! $user->hasLinkedGitHub() || $user->github_refresh_token === null || $thread->hasPublicRepoLimits()) {
            return null;
        }

        return $this->tokens->for($user);
    }

    /**
     * The name and email the person's commits carry: their GitHub noreply address when GitHub is linked.
     *
     * @return array{0: string, 1: string}
     */
    public static function gitIdentity(User $user): array
    {
        $email = $user->hasLinkedGitHub() && $user->github_login !== null
            ? "{$user->github_id}+{$user->github_login}@users.noreply.github.com"
            : $user->email;

        return [$user->name, $email];
    }

    /**
     * Runs as root, then as the person: replaces their token file with stdin (an empty stdin removes it) and sets their
     * git identity and credential helper. Root never writes inside the person's home.
     */
    public static function writeScript(User $user): string
    {
        $name = SandboxShellUser::nameFor($user);
        [$gitName, $gitEmail] = self::gitIdentity($user);
        $marker = SandboxShellUser::MARKER;
        $noUser = self::NO_USER;
        $helper = escapeshellarg(self::CREDENTIAL_HELPER);
        $inner = escapeshellarg(<<<SH
set -e
umask 077
mkdir -p "\$HOME/.config/yak"
chmod 700 "\$HOME/.config" "\$HOME/.config/yak"
tmp=\$(mktemp "\$HOME/.config/yak/.gh-token.XXXXXX")
cat > "\$tmp"
if [ -s "\$tmp" ]; then mv -f "\$tmp" "\$HOME/.config/yak/gh-token"; else rm -f "\$tmp" "\$HOME/.config/yak/gh-token"; fi
git config --global user.name "\$1"
git config --global user.email "\$2"
git config --global --replace-all credential.https://github.com.helper {$helper}
SH);
        $arguments = escapeshellarg($gitName) . ' ' . escapeshellarg($gitEmail);

        return <<<SH
[ -e {$marker} ] || exit 40
id {$name} >/dev/null 2>&1 || exit {$noUser}
exec setpriv --reuid={$name} --regid={$name} --init-groups env HOME=/home/{$name} sh -c {$inner} sh {$arguments}

SH;
    }

    /** Runs as root: succeeds while the person has an SSH session in the sandbox; otherwise removes their token file and exits {@see NO_SHELL}. */
    public static function checkScript(User $user): string
    {
        $name = SandboxShellUser::nameFor($user);
        $noShell = self::NO_SHELL;

        return <<<SH
id {$name} >/dev/null 2>&1 || exit {$noShell}
if pgrep -u {$name} -f '^sshd(-session)?: {$name}@' >/dev/null; then exit 0; fi
setpriv --reuid={$name} --regid={$name} --init-groups rm -f /home/{$name}/.config/yak/gh-token
exit {$noShell}

SH;
    }

    /**
     * @return list<string>
     */
    private static function asRoot(string $script): array
    {
        return ['sh', '-c', 'script="$(printf %s ' . escapeshellarg(base64_encode($script)) . ' | base64 -d)" && sudo -n sh -c "$script"'];
    }

    /**
     * @return array<string, array{thread_id: int, user_id: int, token: ?string, placed_at: int}>
     */
    private function entries(): array
    {
        return Cache::get(self::INDEX_KEY, []);
    }

    /**
     * @param  array{thread_id: int, user_id: int, token: ?string, placed_at: int}  $entry
     */
    private function remember(string $key, array $entry): void
    {
        Cache::lock(self::INDEX_KEY . ':lock', 10)->block(5, function () use ($key, $entry): void {
            Cache::forever(self::INDEX_KEY, [...$this->entries(), $key => $entry]);
        });
    }

    private function forget(string $key): void
    {
        Cache::lock(self::INDEX_KEY . ':lock', 10)->block(5, function () use ($key): void {
            $entries = $this->entries();
            unset($entries[$key]);
            Cache::forever(self::INDEX_KEY, $entries);
        });
    }
}
