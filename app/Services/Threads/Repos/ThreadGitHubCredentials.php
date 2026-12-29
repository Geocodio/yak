<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubUserTokens;
use App\DataTransferObjects\GhIdentity;
use App\Enums\ThreadSandboxState;
use App\Exceptions\PushRightNotTaken;
use App\Jobs\RetirePersonGhTokensJob;
use App\Jobs\Threads\EndLostSandboxTokensJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\PushHold;
use App\Services\IncusSandboxManager;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\ShellGitHubCredentials;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\PublicRepos\RepositoryReach;
use App\Services\Threads\ThreadPublishGuard;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Gives a thread sandbox its GitHub tokens. The git credential helper holds
 * a token with contents write limited to the thread's repositories (the
 * sandbox pushes work in progress), and only contents read while the work of
 * a private thread waits for its owner. The agent's `gh` wrapper holds the
 * agent token, which writes issues and pull requests and reads everything else
 * in the repositories it names (see AppService::getAgentInstallationToken and
 * RepositoryReach), or, during a turn that works for a person with a linked GitHub account, that person's own GitHub App
 * token (see ThreadGhIdentity), which ends at GitHub once the turn is over. A thread under public repo limits gets both tokens for its own repositories only; any
 * other thread never gets a token that names a public repository.
 * Token values travel on stdin only and never appear in a command line.
 */
class ThreadGitHubCredentials
{
    private const GIT_TOKEN_FILE = '/home/yak/.config/yak/git-token';

    private const GH_TOKEN_FILE = '/home/yak/.config/yak/gh-token';

    /** Installation tokens live an hour; anything older than this is replaced before Yak or Claude pushes. */
    private const FRESH_SECONDS = 45 * 60;

    private const LIFETIME_SECONDS = 60 * 60;

    /** A GitHub App user token lives eight hours. */
    private const PERSON_LIFETIME_SECONDS = 8 * 60 * 60;

    /** Longer than the calls to GitHub and the sandbox for one change take. */
    private const LOCK_SECONDS = 120;

    private const LOCK_WAIT_SECONDS = 15;

    /** After this no call to end a lost token starts, and the longest one still fits in the lock. */
    private const int ENDING_SECONDS = 45;

    private const CREDENTIAL_HELPER = '!f() { echo protocol=https; echo host=github.com; echo username=x-access-token; echo "password=$(cat ' . self::GIT_TOKEN_FILE . ')"; }; f';

    /** Longer than any push takes, so a job that dies mid-push does not leave the thread with a token that pushes. */
    private const int PUSHING_SECONDS = 600;

    /** @var array<int, true> holders whose retirement job is queued when the lock is released */
    private array $retryAfterLock = [];

    public function __construct(private AppService $github, private SandboxManager $sandboxes) {}

    /** Mints fresh tokens whatever the sandbox holds. */
    public function install(Thread $thread): void
    {
        $this->exclusively($thread, $this->write(...));
    }

    /**
     * Mints new tokens when the ones in the sandbox may have expired, so a push long after the last turn or
     * restore still authenticates, and when the thread may push now and could not before, or the other way round.
     * Only a real sandbox holds tokens.
     */
    public function renew(Thread $thread): void
    {
        if (! $this->sandboxes instanceof IncusThreadSandboxManager) {
            return;
        }

        $this->exclusively($thread, function (Thread $holder): void {
            if (Cache::get($this->freshKey($holder)) !== $this->preparedFor($holder)) {
                $this->write($holder);
            }
        });
    }

    /**
     * {@see renew()} for a caller that can go on without GitHub. It only throws when a thread that may not push could
     * keep a token that pushes.
     */
    public function ensureFresh(Thread $thread): void
    {
        try {
            $this->renew($thread);
        } catch (Throwable $exception) {
            $holder = $this->holder($thread);

            if ($this->gitAccess($holder) === 'read') {
                $this->removeGitToken($holder);
            }

            // A gh token written for an earlier identity must not outlive a failed rewrite; only Yak's own work keeps a file it may rely on.
            if ($holder->lostPrivateAccess() || ThreadGhIdentity::for($holder)->kind !== 'bot' || $this->leavesPushesToYak($holder)) {
                $this->removeGhToken($holder);
            }

            // The current token may still work; the push reports its own failure if it does not.
            Log::warning('Refreshing the sandbox GitHub token failed', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Takes the GitHub tokens from a thread that lost its private access: both token files leave a running sandbox,
     * which gets a git token that only reads and no gh token, and every push and gh token ends at GitHub. A sandbox that is not running changes its token
     * when it wakes. Throws when a token could not be taken back, so the caller tries again.
     */
    public function takeTokensBack(Thread $thread): void
    {
        $this->exclusively($thread, function (Thread $holder): void {
            if ($holder->sandbox_state === ThreadSandboxState::Running) {
                $earlierPush = $this->livePushTokens($holder);
                $earlierGh = $this->liveGhTokens($holder);

                $this->write($holder);
                $this->revokeEarlier($this->pushTokensKey($holder), $earlierPush);
                $this->revokeEarlier($this->ghTokensKey($holder), $earlierGh);

                return;
            }

            Cache::forget($this->freshKey($holder));
            $this->revokeLivePushTokens($holder);
            $this->revokeLiveGhTokens($holder);
            $this->retireOrQueue($holder);
        });
    }

    /**
     * Ends every token of a sandbox that is given up. Nothing is written into it: its server does not answer. The tokens
     * go to a list of their own, so a later try ends each of them, also the one a turn worked with, and never one of the
     * next sandbox. What GitHub does not confirm now, a queued job ends.
     *
     * @param  list<int>  $threadIds  every thread that loses the sandbox
     *
     * @throws LockTimeoutException when somebody writes tokens right now
     */
    public function leaveSandbox(Thread $thread, array $threadIds): void
    {
        $isEnded = false;

        $this->exclusively($thread, function (Thread $holder) use ($threadIds, &$isEnded): void {
            $lost = array_map(fn (int $endsAt): array => [null, $endsAt], [...$this->livePushTokens($holder), ...$this->liveGhTokens($holder)]);
            $personEndsAt = now()->addSeconds(self::PERSON_LIFETIME_SECONDS)->getTimestamp();

            foreach (app(ShellGitHubCredentials::class)->tokensOf($threadIds) as $encrypted => $userId) {
                $lost[$encrypted] = [$userId, $personEndsAt];
            }

            Cache::put(self::lostTokensKey($holder->id), [...self::lostTokens($holder->id), ...$lost, ...$this->livePersonTokens($holder)], self::PERSON_LIFETIME_SECONDS);
            Cache::deleteMultiple([$this->freshKey($holder), $this->pushTokensKey($holder), $this->ghTokensKey($holder), $this->personTokensKey($holder)]);
            app(ShellGitHubCredentials::class)->forgetShellsOf($threadIds);
            $isEnded = $this->endLost($holder->id);
        });

        if (! $isEnded) {
            EndLostSandboxTokensJob::dispatch($thread->id);
        }
    }

    /** The queued retry, also for a thread that was deleted. False while GitHub has not confirmed the end of each token. */
    public function endLostTokens(int $threadId): bool
    {
        return Cache::lock(self::lockKey($threadId), self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, fn (): bool => $this->endLost($threadId));
    }

    /** The caller holds the token lock, so no call to GitHub starts when the lock could end before it. */
    private function endLost(int $threadId): bool
    {
        $lastStartAt = now()->addSeconds(self::ENDING_SECONDS);

        foreach (self::lostTokens($threadId) as $encrypted => [$userId]) {
            if (now() > $lastStartAt) {
                break;
            }

            try {
                $token = Crypt::decryptString($encrypted);
                $isEnded = true;

                if ($userId === null) {
                    $this->github->revokeInstallationToken($token);
                } else {
                    $person = User::query()->find($userId);
                    $isEnded = $person === null || app(GitHubUserTokens::class)->rotateIfStill($person, $token);
                }
            } catch (Throwable $exception) {
                Log::warning('Ending a GitHub token of a sandbox that was given up failed', ['thread' => $threadId, 'error' => $exception->getMessage()]);

                continue;
            }

            if ($isEnded) {
                Cache::put(self::lostTokensKey($threadId), array_diff_key(self::lostTokens($threadId), [$encrypted => true]), self::PERSON_LIFETIME_SECONDS);
            }
        }

        return self::lostTokens($threadId) === [];
    }

    /** @return array<string, array{0: int|null, 1: int}> the person, null for a token of Yak, and when the token ends, by its encrypted value */
    private static function lostTokens(int $threadId): array
    {
        return array_filter(Cache::get(self::lostTokensKey($threadId), []), fn (array $entry): bool => $entry[1] > now()->timestamp);
    }

    private static function lostTokensKey(int $threadId): string
    {
        return "thread-lost-sandbox-tokens:{$threadId}";
    }

    private static function lockKey(int $threadId): string
    {
        return "thread-git-token:{$threadId}";
    }

    /** Whether a sandbox that was given up can still hold this token. */
    private static function isLostToken(int $threadId, #[\SensitiveParameter] string $token): bool
    {
        return array_any(array_keys(self::lostTokens($threadId)), fn (string $encrypted): bool => Crypt::decryptString($encrypted) === $token);
    }

    /**
     * The thread can lose its sandbox while a slow server or GitHub outlives the lock. A token for the old one must not be
     * made or written then: nothing would end it.
     */
    private function assertStillHasSandbox(Thread $thread): void
    {
        $current = Thread::query()->withoutGlobalScopes()->find($thread->id);

        if ($current?->sandboxServer() !== $thread->sandboxServer() || $current->sandbox_container !== $thread->sandbox_container) {
            throw new RuntimeException("Thread {$thread->id} left the sandbox that its GitHub token was for");
        }
    }

    /**
     * Ends the tokens that were live before a new set was written and are still on their list, and drops them from it.
     *
     * @param  array<string, int>  $earlier  when each token ends, by its encrypted value
     */
    private function revokeEarlier(string $key, array $earlier): void
    {
        foreach (array_keys($earlier) as $encrypted) {
            if (! array_key_exists($encrypted, Cache::get($key, []))) {
                continue;
            }

            $this->github->revokeInstallationToken(Crypt::decryptString($encrypted));
            Cache::put($key, array_diff_key(Cache::get($key, []), [$encrypted => true]), self::LIFETIME_SECONDS);
        }
    }

    /** Whether a push token or a gh token was minted for the sandbox of this thread and has not ended. */
    public function holdsTokensToTakeBack(Thread $thread): bool
    {
        $holder = $this->holder($thread);

        return $this->livePushTokens($holder) !== [] || $this->liveGhTokens($holder) !== [] || $this->livePersonTokens($holder) !== [];
    }

    /**
     * Whether the tokens in the sandbox were last prepared for what the thread may do now: the same git access and the
     * same private-access state, without a failed or missing preparation in between. Reads only local state, so a request
     * can refuse to open a shell until a queued renew has finished.
     */
    public function isCurrent(Thread $thread): bool
    {
        if (! $this->sandboxes instanceof IncusThreadSandboxManager || (int) config('yak.channels.github.installation_id') === 0) {
            return true;
        }

        $holder = $this->holder($thread);

        return Cache::get($this->freshKey($holder)) === $this->preparedFor($holder);
    }

    /** What a finished preparation records: the git access, whether the private access was lost, and whose and what `gh` reads. */
    private function preparedFor(Thread $thread): string
    {
        return self::preparedMarker($this->gitAccess($thread), $thread->lostPrivateAccess(), ThreadGhIdentity::for($thread), $this->readableSlugs($thread));
    }

    /**
     * What `gh` may read besides the repositories of the thread: only what everyone who sees the thread can open, because
     * they all see what Claude found.
     *
     * @return list<string>
     */
    private function readableSlugs(Thread $thread): array
    {
        return $thread->hasPublicRepoLimits() ? [] : app(RepositoryPeople::class)->openToReadersOf($thread);
    }

    /**
     * @param  list<string>  $readable
     */
    private static function preparedMarker(string $access, bool $isAccessLost, GhIdentity $identity, array $readable): string
    {
        return $access . ($isAccessLost ? ':private-access-lost' : '') . ':gh-' . $identity->key() . ':reads-' . md5(implode(' ', $readable));
    }

    /** Makes the next ensureFresh mint new tokens, so a permission granted since the last mint takes effect. */
    public function expire(Thread $thread): void
    {
        Cache::forget($this->freshKey($thread));
    }

    /** Mints fresh tokens, for a repository added to a running thread. */
    public function refresh(Thread $thread): void
    {
        $this->install($thread);
    }

    /** Writes the tokens; the person tokens that no longer belong in the sandbox end whether or not the write got through. */
    private function write(Thread $thread): void
    {
        try {
            $this->writeTokens($thread);
        } catch (Throwable $exception) {
            // A failed write leaves a file nobody can vouch for, so the next check writes again.
            Cache::forget($this->freshKey($thread));

            throw $exception;
        } finally {
            $this->retireOrQueue($thread);
        }
    }

    private function writeTokens(Thread $thread): void
    {
        // Every repository of a thread is in one GitHub account, see RepositoryMix::otherAccountInThread().
        $installationId = Repository::installationIdFor($thread->repo === Repository::WORKSPACE_SLUG ? ($this->repositorySlugs($thread)[0] ?? $thread->repo) : $thread->repo);

        if ($installationId === 0) {
            return;
        }

        $access = $this->gitAccess($thread);
        $isAccessLost = $thread->lostPrivateAccess();
        // Recorded as read before minting: rights that change during the mint then no longer match, and the next check writes again.
        $identity = ThreadGhIdentity::for($thread);
        $readable = $this->readableSlugs($thread);
        $prepared = self::preparedMarker($access, $isAccessLost, $identity, $readable);

        // The file goes first, so a failure later leaves no token of another person or Yak's write token behind: a sandbox
        // starts with the agent token, and a person's own file is rewritten below.
        if ($identity->kind !== 'bot' || $this->livePersonTokens($thread) !== []) {
            Cache::forget($this->freshKey($thread));
            $this->removeGhToken($thread);
        }

        if ($isAccessLost) {
            $this->takeEverythingBack($thread);
        } elseif ($access === 'read') {
            $this->takePushTokensBack($thread);
        }

        $slugs = $this->repositorySlugs($thread);

        // A thread that works only in the workspace has no repository to give tokens for.
        if ($slugs === []) {
            Cache::put($this->freshKey($thread), $prepared, self::FRESH_SECONDS);

            return;
        }

        $reach = new RepositoryReach($this->github, $installationId);
        $isLimited = $thread->hasPublicRepoLimits();
        $gitNames = $reach->ownNames($this->fullNames($isLimited ? $this->limitedSlugs($thread) : $this->slugsNotPublic($slugs)));

        if ($gitNames === []) {
            $this->removeGitToken($thread);
        } else {
            $gitPermissions = ['contents' => $access, 'metadata' => 'read'];

            // GitHub rejects a push that touches .github/workflows/ unless the token holds workflows write,
            // and refuses to mint a token asking for a permission the installation has not accepted.
            if ($access === 'write' && ($this->github->installationPermissions($installationId)['workflows'] ?? null) === 'write') {
                $gitPermissions['workflows'] = 'write';
            }

            $this->assertStillHasSandbox($thread);
            $gitToken = $this->github->getScopedInstallationToken($installationId, $gitNames, $gitPermissions);

            if ($access === 'write') {
                $this->rememberPushToken($thread, $gitToken);
            }

            $this->writeTokenFile($thread, self::GIT_TOKEN_FILE, $gitToken);
        }

        $isPersonTokenHeldBack = false;

        // A thread that lost its private access gets no gh token: it writes issues and pull requests and reads every repo it names.
        if (! $isAccessLost) {
            $ghNames = $isLimited ? $gitNames : array_values(array_unique([...$gitNames, ...array_uintersect($reach->nonPublicNames(), $reach->ownNames($this->fullNames($readable)), strcasecmp(...))]));

            if ($ghNames === []) {
                $this->removeGhToken($thread);
            } else {
                // A person token writes wherever the person may, so a thread whose push is held back keeps the read-only agent token.
                $person = $identity->kind === 'person' && $access === 'write' ? $identity->person : null;

                // No person token reaches a sandbox where an old shell of `yak` could still read it.
                if ($person !== null) {
                    SandboxShellUser::ensureReady($this->sandboxes, $thread);
                }

                $personToken = $person === null ? null : app(GitHubUserTokens::class)->for($person);

                // The sandbox that was given up can hold the same token. Until GitHub ends it, this one starts without.
                if ($person !== null && $personToken !== null && self::isLostToken($thread->id, $personToken)) {
                    $isPersonTokenHeldBack = ! app(GitHubUserTokens::class)->rotateIfStill($person, $personToken);
                    $personToken = $isPersonTokenHeldBack ? null : app(GitHubUserTokens::class)->for($person->refresh());
                }

                if ($person !== null && $personToken !== null) {
                    $this->rememberPersonToken($thread, $person, $personToken);
                    $this->writeTokenFile($thread, self::GH_TOKEN_FILE, $personToken);
                    $this->installGhWrapper($thread);
                } else {
                    // A person without a usable token and anyone else who is not Yak's own work gets read access.
                    $this->assertStillHasSandbox($thread);
                    $ghToken = $this->github->getAgentInstallationToken($installationId, $ghNames, $identity->kind !== 'bot' || $this->leavesPushesToYak($thread));
                    $this->rememberGhToken($thread, $ghToken);
                    $this->writeTokenFile($thread, self::GH_TOKEN_FILE, $ghToken);
                }
            }
        }

        // `gh auth setup-git` leaves several entries under this key, and a plain `git config` refuses to replace more than one.
        $configured = $this->sandboxes->exec($thread, ['git', 'config', '--global', '--replace-all', 'credential.https://github.com.helper', self::CREDENTIAL_HELPER]);

        if ($configured->failed()) {
            throw new RuntimeException('Could not configure the git credential helper in the sandbox');
        }

        // Without the marker the next check writes again, with the token of the person.
        $isPersonTokenHeldBack || Cache::put($this->freshKey($thread), $prepared, self::FRESH_SECONDS);
    }

    /**
     * The file goes first, so nothing that fails later leaves a token that pushes. A copy that somebody made of it ends
     * at GitHub; when GitHub is away, the token stays on the list for the next try.
     */
    private function takePushTokensBack(Thread $thread): void
    {
        Cache::forget($this->freshKey($thread));
        $this->removeGitToken($thread);
        $this->revokeLivePushTokens($thread);
    }

    private function revokeLivePushTokens(Thread $thread): void
    {
        foreach (array_keys($this->livePushTokens($thread)) as $encrypted) {
            $this->github->revokeInstallationToken(Crypt::decryptString($encrypted));
        }

        Cache::forget($this->pushTokensKey($thread));
    }

    /**
     * For a thread that lost its private access: both token files go first and nothing is minted before they are gone,
     * then the push tokens and the gh tokens are revoked, each list on its own, so a failure of one does not skip the
     * other. A token that could not be revoked stays on its list. The first failure is thrown after everything was tried.
     */
    private function takeEverythingBack(Thread $thread): void
    {
        Cache::forget($this->freshKey($thread));
        $failures = [];

        foreach ([fn () => $this->removeGitToken($thread), fn () => $this->removeGhToken($thread), fn () => $this->revokeLivePushTokens($thread), fn () => $this->revokeLiveGhTokens($thread)] as $step) {
            try {
                $step();
            } catch (Throwable $exception) {
                $failures[] = $exception;
            }
        }

        if ($failures !== []) {
            throw $failures[0];
        }
    }

    private function removeGitToken(Thread $thread): void
    {
        if ($this->sandboxes->exec($thread, ['rm', '-f', self::GIT_TOKEN_FILE])->failed()) {
            throw new PushRightNotTaken;
        }
    }

    private function removeGhToken(Thread $thread): void
    {
        if ($this->sandboxes->exec($thread, ['rm', '-f', self::GH_TOKEN_FILE])->failed()) {
            throw new PushRightNotTaken;
        }
    }

    private function revokeLiveGhTokens(Thread $thread): void
    {
        foreach (array_keys($this->liveGhTokens($thread)) as $encrypted) {
            $this->github->revokeInstallationToken(Crypt::decryptString($encrypted));
        }

        Cache::forget($this->ghTokensKey($thread));
    }

    private function rememberGhToken(Thread $thread, string $token): void
    {
        Cache::put($this->ghTokensKey($thread), [...$this->liveGhTokens($thread), Crypt::encryptString($token) => now()->addSeconds(self::LIFETIME_SECONDS)->timestamp], self::LIFETIME_SECONDS);
    }

    /**
     * @return array<string, int> when each gh token ends, by its encrypted value
     */
    private function liveGhTokens(Thread $thread): array
    {
        return array_filter(Cache::get($this->ghTokensKey($thread), []), fn (int $endsAt): bool => $endsAt > now()->timestamp);
    }

    private function ghTokensKey(Thread $thread): string
    {
        return "thread-gh-tokens:{$thread->id}";
    }

    /**
     * Ends the person tokens this thread's sandbox held, except the one an active turn carries, by rotating them at
     * GitHub, which ends the old access token. A token GitHub has not confirmed ended stays on the list and a queued
     * job tries again. It needs no running sandbox.
     */
    public function retirePersonTokens(Thread $thread): void
    {
        $this->exclusively($thread, function (Thread $holder): void {
            $this->forgetMarkerOfPersonTokens($holder);
            $this->retireOrQueue($holder);
        });
    }

    /** The queued retry: throws while a token is still live, so the queue tries again after its backoff. */
    public function retryPersonTokens(Thread $thread): void
    {
        $this->exclusively($thread, function (Thread $holder): void {
            $this->forgetMarkerOfPersonTokens($holder);

            if (! $this->retireEarlierPersonTokens($holder, $this->tokenInUse($holder))) {
                throw new RuntimeException('A GitHub user token of a sandbox is still live');
            }
        });
    }

    /** The same for a thread that was deleted: its tokens outlive its row, and nothing uses them any more. */
    public function retryPersonTokensOfDeleted(int $threadId): void
    {
        $deleted = (new Thread)->forceFill(['id' => $threadId]);

        Cache::lock(self::lockKey($threadId), self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, function () use ($deleted): void {
            if (! $this->retireEarlierPersonTokens($deleted, null)) {
                throw new RuntimeException('A GitHub user token of a deleted thread is still live');
            }
        });
    }

    /** Ending a person's token leaves the file stale, so the next check rewrites it. */
    private function forgetMarkerOfPersonTokens(Thread $holder): void
    {
        if ($this->livePersonTokens($holder) !== []) {
            Cache::forget($this->freshKey($holder));
        }
    }

    private function retireOrQueue(Thread $holder): void
    {
        try {
            $isRetired = $this->retireEarlierPersonTokens($holder, $this->tokenInUse($holder));
        } catch (Throwable $exception) {
            Log::warning('Ending a GitHub user token failed', ['thread' => $holder->id, 'error' => $exception->getMessage()]);
            $isRetired = false;
        }

        // Queued once the lock is free: a sync queue runs the job at once and it needs the lock.
        if (! $isRetired) {
            $this->retryAfterLock[$holder->id] = true;
        }
    }

    /**
     * Whether every person token on the list except `$kept` is confirmed ended at GitHub, and so is gone from the list.
     * One that GitHub did not confirm stays on it.
     */
    private function retireEarlierPersonTokens(Thread $thread, ?string $kept): bool
    {
        $key = $this->personTokensKey($thread);
        $isRetired = true;

        foreach ($this->livePersonTokens($thread) as $encrypted => [$userId]) {
            $token = Crypt::decryptString($encrypted);
            if ($token === $kept) {
                continue;
            }

            $person = User::query()->find($userId);

            if ($person !== null) {
                if (! app(GitHubUserTokens::class)->rotateIfStill($person, $token)) {
                    $isRetired = false;

                    continue;
                }
            }

            Cache::put($key, array_diff_key(Cache::get($key, []), [$encrypted => true]), self::PERSON_LIFETIME_SECONDS);
        }

        return $isRetired;
    }

    /** The person token a turn that is active now carries, which a retirement must leave alone. */
    private function tokenInUse(Thread $thread): ?string
    {
        $identity = ThreadGhIdentity::for($thread);

        return $identity->kind === 'person' && ! $thread->lostPrivateAccess() ? $identity->person?->github_access_token : null;
    }

    private function rememberPersonToken(Thread $thread, User $person, string $token): void
    {
        $others = array_filter($this->livePersonTokens($thread), fn (array $entry, string $encrypted): bool => Crypt::decryptString($encrypted) !== $token, ARRAY_FILTER_USE_BOTH);

        Cache::put($this->personTokensKey($thread), [...$others, Crypt::encryptString($token) => [$person->id, now()->addSeconds(self::PERSON_LIFETIME_SECONDS)->timestamp]], self::PERSON_LIFETIME_SECONDS);
    }

    /**
     * @return array<string, array{0: int, 1: int}> the person and when the token ends, by its encrypted value
     */
    private function livePersonTokens(Thread $thread): array
    {
        return array_filter(Cache::get($this->personTokensKey($thread), []), fn (array $entry): bool => $entry[1] > now()->timestamp);
    }

    private function personTokensKey(Thread $thread): string
    {
        return "thread-gh-person-tokens:{$thread->id}";
    }

    /** Puts the `gh` wrapper on PATH, so a sandbox made before the wrapper existed reads the token file too. */
    private function installGhWrapper(Thread $thread): void
    {
        if ($this->sandboxes instanceof IncusThreadSandboxManager) {
            app(IncusSandboxManager::class)->installGhWrapper($this->sandboxes->containerName($thread));
        }
    }

    private function rememberPushToken(Thread $thread, string $token): void
    {
        Cache::put($this->pushTokensKey($thread), [...$this->livePushTokens($thread), Crypt::encryptString($token) => now()->addSeconds(self::LIFETIME_SECONDS)->timestamp], self::LIFETIME_SECONDS);
    }

    /**
     * @return array<string, int> when each token ends, by its encrypted value
     */
    private function livePushTokens(Thread $thread): array
    {
        return array_filter(Cache::get($this->pushTokensKey($thread), []), fn (int $endsAt): bool => $endsAt > now()->timestamp);
    }

    /**
     * One change of tokens at a time, seen with the rights the thread has now: the caller may hold a thread from before
     * it became private.
     *
     * @param  Closure(Thread): void  $change
     */
    private function exclusively(Thread $thread, Closure $change): void
    {
        $holder = $this->holder($thread);

        try {
            Cache::lock(self::lockKey($holder->id), self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, fn () => $change($this->holder($holder)));
        } finally {
            if (isset($this->retryAfterLock[$holder->id])) {
                unset($this->retryAfterLock[$holder->id]);

                rescue(fn () => RetirePersonGhTokensJob::dispatch($holder->id));
            }
        }
    }

    /** The thread whose sandbox gets the tokens, as it is now. A Research sub-thread works in the sandbox of its parent. */
    private function holder(Thread $thread): Thread
    {
        return Thread::query()->withoutGlobalScopes()->findOrFail($thread->sharesParentSandbox() ? $thread->parent_thread_id : $thread->id);
    }

    /** What the git token of the sandbox may do with the contents of the repositories. */
    private function gitAccess(Thread $thread): string
    {
        return ThreadPublishGuard::holdsBack($thread) || $thread->lostPrivateAccess() || $this->leavesPushesToYak($thread) ? 'read' : 'write';
    }

    /** Whether the tokens only read because somebody without write access asked, and Yak is not pushing right now. */
    private function leavesPushesToYak(Thread $thread): bool
    {
        return $this->runningPushes($thread) === [] && app(PushHold::class)->applies($thread);
    }

    /**
     * Gives the sandbox a token that pushes for a push of Yak itself, when Claude may not push there. The caller ends it
     * with {@see endPush()}, also when the push fails.
     *
     * @return string|null what the caller ends the push with, or null when Claude may push itself: nothing is to be ended
     */
    public function startPush(Thread $thread): ?string
    {
        $holder = $this->holder($thread);

        if (! app(PushHold::class)->applies($holder)) {
            return null;
        }

        $push = (string) Str::uuid();
        $this->changePushes($holder, fn (array $running): array => [...$running, $push => now()->addSeconds(self::PUSHING_SECONDS)->getTimestamp()]);

        try {
            $this->ensureFresh($thread);
        } catch (Throwable $exception) {
            $this->changePushes($holder, fn (array $running): array => array_diff_key($running, [$push => true]));

            throw $exception;
        }

        return $push;
    }

    /**
     * Takes the tokens of {@see startPush()} back and ends them at GitHub, once no other push of Yak uses them.
     */
    public function endPush(Thread $thread, string $push): void
    {
        if ($this->changePushes($this->holder($thread), fn (array $running): array => array_diff_key($running, [$push => true])) !== []) {
            return;
        }

        if (! $this->sandboxes instanceof IncusThreadSandboxManager) {
            return;
        }

        try {
            $this->takeTokensBack($thread);
        } catch (Throwable $exception) {
            report($exception);
            // Whatever GitHub answered, no token that writes stays in the sandbox.
            $this->ensureFresh($thread);
        }
    }

    /**
     * The pushes of Yak that run in the sandbox after the change. Each ends by itself, so a job that dies in the middle of
     * one is not kept alive by the pushes after it.
     *
     * @param  Closure(array<string, int>): array<string, int>  $change
     * @return array<string, int>
     */
    private function changePushes(Thread $holder, Closure $change): array
    {
        $key = $this->pushingKey($holder);

        return Cache::lock("{$key}:change", 10)->block(5, function () use ($holder, $key, $change): array {
            $running = $change($this->runningPushes($holder));
            $running === [] ? Cache::forget($key) : Cache::put($key, $running, self::PUSHING_SECONDS);

            return $running;
        });
    }

    /**
     * @return array<string, int> when each running push of Yak counts as over, by its id
     */
    private function runningPushes(Thread $holder): array
    {
        return array_filter((array) Cache::get($this->pushingKey($holder), []), fn (int $endsAt): bool => $endsAt > now()->timestamp);
    }

    private function pushingKey(Thread $holder): string
    {
        return "thread-git-yak-pushes:{$holder->id}";
    }

    private function pushTokensKey(Thread $thread): string
    {
        return "thread-git-push-tokens:{$thread->id}";
    }

    private function freshKey(Thread $thread): string
    {
        return "thread-git-token-fresh:{$thread->id}";
    }

    /**
     * @return list<string>
     */
    private function repositorySlugs(Thread $thread): array
    {
        return array_values(array_unique(array_filter(
            $thread->repositories()->pluck('repo')->all() ?: [$thread->repo],
            fn (string $slug): bool => $slug !== Repository::WORKSPACE_SLUG,
        )));
    }

    /**
     * The one repository a limited thread names in a token: its own, and none for a sub-thread of a limited parent that
     * works in another repo.
     *
     * @return list<string>
     */
    private function limitedSlugs(Thread $thread): array
    {
        return RepositoryMix::isRefusedSubThread($thread) ? [] : [$thread->repo];
    }

    /**
     * The slugs of repositories that Yak stores as private. A repository without a row is unknown, so it is left out.
     *
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function slugsNotPublic(array $slugs): array
    {
        $private = Repository::query()->whereIn('slug', $slugs)->get()
            ->reject(fn (Repository $repository): bool => $repository->isPublicOnGitHub())
            ->map(fn (Repository $repository): string => $repository->slug)
            ->all();

        return array_values($private);
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function fullNames(array $slugs): array
    {
        return array_map(fn (string $slug): string => Repository::githubNameFor($slug), $slugs);
    }

    private function writeTokenFile(Thread $thread, string $path, string $token): void
    {
        $this->assertStillHasSandbox($thread);
        $written = $this->sandboxes->exec($thread, ['sh', '-c', 'umask 077 && mkdir -p "$(dirname "$1")" && cat > "$1"', 'sh', $path], stdin: $token);

        if ($written->failed()) {
            throw new RuntimeException('Could not write a GitHub token into the sandbox');
        }
    }
}
