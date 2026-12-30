<?php

namespace App\Services\Reviews\App;

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\DeploymentStatus;
use App\Exceptions\ShellNotReady;
use App\Jobs\Reviews\PrepareCopyShellJob;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\Repository;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Services\Datasets\DatasetVolumes;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SshPublicKey;
use App\Services\Ssh\SshWakeResult;
use App\Services\Ssh\TerminalSessions;
use App\Services\Ssh\TerminalTokens;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * A person's terminal in their own running copy. It uses the shell user, the one-time tokens and the host programs of the
 * terminal of a thread. Two things differ. Nobody but the owner of the copy gets in, not even an admin. And the code of the
 * pull request runs beside the shell, so no GitHub token of the person and no Claude account ever goes into the sandbox. The
 * credentials that Yak used to build the copy leave it before the first shell opens.
 */
class ReviewCopyShells
{
    /** Asks for a start of the sandbox at most this often, because the page asks every two seconds. */
    private const int START_EVERY_SECONDS = 15;

    private const int KEYS_SECONDS = 86400;

    /** How many times a person moves off a name that the sandbox already has. */
    private const int RENAME_ROUNDS = 3;

    public function __construct(
        private readonly ReviewCopies $copies,
        private readonly RepositoryPeople $people,
        private readonly DeploymentContainerManager $containers,
        private readonly DatasetVolumes $volumes,
        private readonly IncusSandboxManager $sandbox,
        private readonly TerminalSessions $sessions,
        private readonly TerminalTokens $tokens,
    ) {}

    /**
     * Why this person gets no shell, or null. Asked for the page, for the token and again while the shell is open.
     *
     * @return 'copy_closed'|'copy_refused'|'copy_removed'|'no_sandbox'|'not_found'|null
     */
    public function denial(?User $user, ?ReviewCopy $copy): ?string
    {
        if ($copy === null) {
            return 'copy_removed';
        }

        $repository = Repository::query()->withoutGlobalScopes()->find($copy->repository_id);
        $code = $copy->status === DeploymentStatus::Failed ? ($copy->review_state['code'] ?? null) : null;

        return match (true) {
            $user === null || $copy->review_user_id !== $user->id || $repository === null || ! $this->people->canSee($user, $repository) => 'not_found',
            in_array($copy->status, [DeploymentStatus::Destroying, DeploymentStatus::Destroyed], true) => 'copy_removed',
            $code === 'closed' => 'copy_closed',
            $code === 'refused' => 'copy_refused',
            $code === 'no_recipe' || ($copy->review_state['shell'] ?? null) === 'gone' => 'no_sandbox',
            default => null,
        };
    }

    /** A shell that is open may stay open. */
    public function mayStay(?User $user, ?ReviewCopy $copy): bool
    {
        return $copy !== null && $this->denial($user, $copy) === null && $copy->isSandboxUp();
    }

    /** Never waits for the sandbox: it answers waiting, queues the work, and the page asks again. */
    public function open(User $user, ?ReviewCopy $copy, string $origin): TerminalSessionResult
    {
        if (! in_array($origin, $this->sessions->allowedOrigins(), true)) {
            return TerminalSessionResult::refused('origin_not_allowed');
        }

        $denial = $this->denial($user, $copy);

        if ($copy === null || $denial !== null) {
            return TerminalSessionResult::refused((string) $denial);
        }

        $this->copies->touch($copy);

        if ($copy->status === DeploymentStatus::Hibernated) {
            $this->copies->wake($copy);
        } elseif ($copy->status === DeploymentStatus::Failed && ! $copy->runsForShell() && Cache::add("review-copy-shell-start:{$copy->id}", true, self::START_EVERY_SECONDS)) {
            RunReviewCopyJob::dispatch($copy->id, 'shell');
        }

        if (! $copy->isSandboxUp()) {
            $isFull = ($copy->review_state['shell'] ?? null) === 'waits' || ($copy->review_state['code'] ?? null) === 'waiting';

            return TerminalSessionResult::waiting($isFull ? 'review_places' : null);
        }

        if (! Cache::get($this->readyKey($copy), false)) {
            PrepareCopyShellJob::dispatch($copy->id);

            return TerminalSessionResult::waiting(null);
        }

        $this->markUsed($copy);

        // Like a visit to the app: from here on the data can be another than the one the copy started with.
        if (! isset($copy->review_state['opened'], $copy->review_state['had_shell'])) {
            $copy->putState(['opened' => true, 'had_shell' => true]);
        }

        $token = $this->tokens->issue($user, $copy, $origin);

        return TerminalSessionResult::ready(TerminalSessions::socketUrl() . '?token=' . $token, $token, now()->addSeconds((int) config('yak.ssh.terminal_token_ttl'))->toIso8601String());
    }

    /** What the host hears when a connection arrives. The page wakes a copy, a connection never does. */
    public function hostState(ReviewCopy $copy): SshWakeResult
    {
        if ($this->denial($copy->person, $copy) !== null) {
            return new SshWakeResult('no_sandbox');
        }

        return $copy->isSandboxUp() ? new SshWakeResult('ready', $copy->container_name) : new SshWakeResult('waiting', message: 'The running copy is starting.');
    }

    /** The host says every minute that a shell is open. It closes a shell itself after 30 minutes without a key. */
    public function markUsed(ReviewCopy $copy): void
    {
        $this->copies->touch($copy);
        Cache::put($this->openKey($copy), true, (int) config('yak.threads.session_activity_seconds'));
    }

    public function hasOpenShell(ReviewCopy $copy): bool
    {
        return Cache::has($this->openKey($copy));
    }

    /** Starts only the sandbox of a copy whose app failed, without another try to start the app. */
    public function startSandbox(ReviewCopy $copy): void
    {
        if ($copy->status !== DeploymentStatus::Failed || $copy->runsForShell() || $this->denial($copy->person, $copy) !== null) {
            return;
        }

        if (! $this->copies->takePlace($copy, forShell: true)) {
            $copy->putState(['shell' => 'waits']);

            return;
        }

        try {
            $this->containers->startContainer($copy);
            $copy->putState(['shell' => null]);
        } catch (Throwable $exception) {
            Log::channel('yak')->info('The sandbox of a failed review copy did not start', ['copy' => $copy->id, 'error' => $exception->getMessage()]);
            // A copy can fail before it has a sandbox. Then only a new copy helps. After any other failure the page asks again.
            $isGone = $this->volumes->instanceState($copy->container_name) === DatasetVolumes::GONE;
            $copy->putState(['shell' => $isGone ? 'gone' : null, 'awake' => null]);
        }
    }

    /** Makes the sandbox ready for the shell. It does nothing while the sandbox still boots: the page asks again. */
    public function prepare(ReviewCopy $copy): void
    {
        if (! $copy->isSandboxUp() || $this->sandbox->run($copy->container_name, 'true', timeout: 30, asRoot: true)->failed()) {
            return;
        }

        // The person can use Docker, so nothing in the sandbox is hidden from them. What Yak or its team put there for the
        // build goes before the first key: it can open more than this person may see. No later step puts it back.
        $this->sandbox->removePrivateAccess($copy->container_name);

        if ($this->mustRestart($copy)) {
            // The job of the copy does it, so no start and no case loses its sandbox halfway. The page asks again meanwhile.
            $isSettingCase = $copy->status === DeploymentStatus::Running && ($copy->review_state['case']['status'] ?? null) === 'setting';

            if ($copy->status !== DeploymentStatus::Starting && ! $isSettingCase && Cache::add("review-copy-shell-restart:{$copy->id}", true, self::START_EVERY_SECONDS)) {
                RunReviewCopyJob::dispatch($copy->id, 'variables');
            }

            return;
        }

        if ($this->sandbox->run($copy->container_name, IncusSandboxManager::CLEAR_CREDENTIALS, timeout: 30)->failed()) {
            throw new RuntimeException('Taking the GitHub credentials out of a running copy failed.');
        }

        foreach ([SandboxShellUser::prepareScript() => 900, SandboxShellUser::healScript() => 600, self::welcomeScript($copy) => 30] as $script => $seconds) {
            $result = $this->asRoot($copy, $script, timeout: $seconds);

            if ($result->failed()) {
                throw new RuntimeException('Preparing a running copy for a shell failed: ' . trim($result->errorOutput()));
            }
        }

        Cache::put($this->readyKey($copy), true, SandboxShellUser::READY_SECONDS);
    }

    /** Ends every process that still has the operator's variables, once for each sandbox. */
    public function restartWithoutVariables(ReviewCopy $copy): void
    {
        if (($copy->status !== DeploymentStatus::Running && ! $copy->runsForShell()) || ! $this->mustRestart($copy)) {
            return;
        }

        // The copy can have started over since this was asked for, and a new sandbox has the variables again.
        $this->sandbox->removePrivateAccess($copy->container_name);

        if ($this->copies->sleep($copy)) {
            $copy->putState(['variables_out' => true]);
            $this->copies->wake($copy, keepsPlace: true);
        }
    }

    /** A process that runs keeps the operator's variables it started with, and root can read them. A restart ends that. */
    private function mustRestart(ReviewCopy $copy): bool
    {
        return IncusSandboxManager::passthroughNames() !== []
            && ! isset($copy->review_state['variables_out'])
            && Repository::query()->withoutGlobalScopes()->find($copy->repository_id)?->isPublicOnGitHub() !== true;
    }

    /**
     * Lets a short-lived key of the terminal in, as the person's own user. No key of the person's computers goes in.
     *
     * @throws ShellNotReady
     * @throws LockTimeoutException
     */
    public function addKey(ReviewCopy $copy, User $user, SshPublicKey $key, int $seconds): void
    {
        // Several shells open at once after a sleep, and each write replaces the whole file.
        Cache::lock("review-copy-keys:{$copy->id}", 30)->block(4, function () use ($copy, $user, $key, $seconds): void {
            $keys = [...$this->liveKeys($copy), $key->fingerprint => ['line' => $key->line(), 'expires_at' => now()->getTimestamp() + $seconds]];

            $this->writeKeys($copy, $user->id, $keys);
            Cache::put($this->keysKey($copy), $keys, self::KEYS_SECONDS);
        });
    }

    /** Takes keys out whose time is over. A copy that sleeps lets nobody in, so its keys wait. */
    public function sweepKeys(): void
    {
        foreach (ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->get() as $copy) {
            // One sandbox that does not answer must not stop the others; the next sweep tries again.
            rescue(function () use ($copy): void {
                $live = $this->liveKeys($copy);

                if ($copy->isSandboxUp() && count($live) !== count(Cache::get($this->keysKey($copy), []))) {
                    try {
                        $this->writeKeys($copy, $copy->review_user_id, $live);
                    } catch (ShellNotReady) {
                        // The copy started over, so the keys went away with the earlier sandbox.
                        $live = [];
                    }

                    Cache::put($this->keysKey($copy), $live, self::KEYS_SECONDS);
                }
            });
        }
    }

    /**
     * @param  array<string, array{line: string, expires_at: int}>  $keys
     */
    private function writeKeys(ReviewCopy $copy, int $userId, array $keys): void
    {
        for ($round = 0; $round <= self::RENAME_ROUNDS; $round++) {
            $name = SandboxShellUser::nameFor($userId);
            $lines = array_map(fn (array $key): string => "{$name} restrict,pty {$key['line']}\n", $keys);
            $result = $this->asRoot($copy, SandboxShellUser::keysScript() . self::dockerScript($name), implode('', $lines));

            if ($result->exitCode() === SandboxShellUser::NOT_READY) {
                Cache::forget($this->readyKey($copy));

                throw new ShellNotReady;
            }

            if ($result->failed()) {
                throw new RuntimeException('Writing the keys of a running copy failed: ' . trim($result->errorOutput()));
            }

            // The sandbox has a user of its own by this name, so the person moves to the next free one.
            if (! str_contains($result->output(), "taken {$name}")) {
                return;
            }

            SandboxShellUser::moveOffTakenName($name);
        }
    }

    /**
     * The person may use Docker here, for `docker compose exec`. That is as much as root, which a thread keeps from people
     * because they share its sandbox. This sandbox has one person, and holds nothing of anybody else.
     */
    private static function dockerScript(string $name): string
    {
        $group = SandboxShellUser::GROUP;

        return <<<SH
if id -nG {$name} 2>/dev/null | tr ' ' '\\n' | grep -qx {$group} && getent group docker >/dev/null; then usermod -aG docker {$name}; fi

SH;
    }

    /** What a new shell says, in place of the text for threads, and the folder it starts in. */
    private static function welcomeScript(ReviewCopy $copy): string
    {
        $side = $copy->review_side === 'base' ? 'before this change' : 'with this change';
        $workspace = escapeshellarg(IncusSandboxManager::workspacePath());
        $profile = escapeshellarg(<<<SH
case \$- in *i*)
    printf '%s\\n' 'Your own copy of pull request #{$copy->pr_number}, {$side}.' 'Changes in this copy are not saved to the pull request.' ''
    cd {$workspace}
;; esac

SH);

        return "printf '%s' {$profile} > /etc/profile.d/yak-motd.sh";
    }

    private function asRoot(ReviewCopy $copy, string $script, ?string $input = null, int $timeout = 60): ProcessResult
    {
        return $this->sandbox->run($copy->container_name, 'sh -c ' . escapeshellarg($script), timeout: $timeout, asRoot: true, input: $input);
    }

    /**
     * @return array<string, array{line: string, expires_at: int}>
     */
    private function liveKeys(ReviewCopy $copy): array
    {
        return array_filter(Cache::get($this->keysKey($copy), []), fn (array $key): bool => $key['expires_at'] > now()->getTimestamp());
    }

    /** Changes with every start of the sandbox, so a copy that started over is prepared again. */
    private function readyKey(ReviewCopy $copy): string
    {
        return "review-copy-shell-ready:{$copy->id}:" . ($copy->review_state['started_at'] ?? 0) . ':' . ($copy->review_state['awake'] ?? 0);
    }

    /** Belongs to one start of the sandbox: a shell of an earlier one ended with it. */
    private function openKey(ReviewCopy $copy): string
    {
        return "review-copy-shell-open:{$copy->id}:" . ($copy->review_state['started_at'] ?? 0);
    }

    private function keysKey(ReviewCopy $copy): string
    {
        return "review-copy-shell-keys:{$copy->id}";
    }
}
