<?php

namespace App\Services\Ssh;

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\PrepareShellUserJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;

/**
 * The one rule for opening a shell in a thread's sandbox, shared by the web and the app.
 */
class TerminalSessions
{
    public function __construct(
        private readonly SshAccess $access,
        private readonly ThreadSandbox $sandbox,
        private readonly TerminalTokens $tokens,
        private readonly SandboxCapacity $capacity,
        private readonly SandboxServers $servers,
    ) {}

    /**
     * Never wakes or restores a sandbox in the request: it answers waiting and queues the wake, and a web caller (`$restoresInline`) also retries a failed restore that way, where the app reports it instead.
     */
    public function open(User $user, Thread $thread, string $origin, bool $restoresInline = true): TerminalSessionResult
    {
        if (! in_array($origin, $this->allowedOrigins(), true)) {
            return TerminalSessionResult::refused('origin_not_allowed');
        }

        $denial = $this->access->denial($user, $thread);

        if (in_array($denial, ['thread_closed', 'thread_owned_by_device'], true)) {
            return TerminalSessionResult::refused($denial);
        }

        if (ThreadRecovery::isRestoreQueued($thread)) {
            $limit = $thread->blocked_reason === ThreadBlockReason::WaitingForSandbox
                ? $this->capacity->needsEviction($thread)?->value
                : null;

            return TerminalSessionResult::waiting($limit, restoring: true);
        }

        if (! $restoresInline && $thread->blocked_reason === ThreadBlockReason::RestoreFailed) {
            return TerminalSessionResult::restoreFailed();
        }

        if ($denial !== null) {
            return TerminalSessionResult::refused($denial);
        }

        WakeThreadSandboxJob::request($thread);
        $thread->refresh();

        if (($refusal = WakeThreadSandboxJob::takeRefusal($thread)) !== null) {
            return TerminalSessionResult::refused($refusal);
        }

        if (! $this->servers->isReachable($thread->sandboxServer())) {
            return TerminalSessionResult::refused(SandboxServerUnreachable::CODE);
        }

        if (! WakeThreadSandboxJob::isAwake($thread)) {
            $isWaitingForSlot = $thread->blocked_reason === ThreadBlockReason::WaitingForSandbox;
            $needsRestore = $thread->blocked_reason === ThreadBlockReason::RestoreFailed
                || in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true);

            return TerminalSessionResult::waiting($isWaitingForSlot ? $this->capacity->needsEviction($thread)?->value : null, restoring: $needsRestore);
        }

        // A sandbox that was running before shells moved to a user per person is prepared by a job, and the page's 202 loop asks again.
        if (! Cache::get(SandboxShellUser::readyCacheKey($thread), false)) {
            PrepareShellUserJob::dispatch($thread->id);

            return TerminalSessionResult::waiting(null);
        }

        // The terminal's first heartbeat comes after the socket connects; a cold start that settles before it must not pause the sandbox.
        $this->sandbox->markSessionOpen($thread);
        $token = $this->tokens->issue($user, $thread, $origin);

        return TerminalSessionResult::ready(
            self::socketUrl() . '?token=' . $token,
            $token,
            now()->addSeconds((int) config('yak.ssh.terminal_token_ttl'))->toIso8601String(),
        );
    }

    /**
     * @return list<string>
     */
    public function allowedOrigins(): array
    {
        $parts = parse_url((string) config('app.url'));
        $appOrigin = isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : null;

        return array_values(array_filter([...(array) config('yak.ssh.terminal_allowed_origins'), $appOrigin]));
    }

    public static function socketUrl(): string
    {
        $configured = config('yak.ssh.terminal_ws_url');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return preg_replace('/^http/', 'ws', rtrim((string) config('app.url'), '/')) . '/terminal/ws';
    }
}
