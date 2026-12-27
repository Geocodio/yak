<?php

namespace App\Services\Connections;

use App\DataTransferObjects\ConnectionAnswer;
use App\Enums\AutomationEffectKind;
use App\Exceptions\ConnectionNeedsSignIn;
use App\Exceptions\ConnectionRefused;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationLedger;
use App\Services\Automations\ConnectionToolKind;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Throwable;

/**
 * Calls one tool of a connection on behalf of a person. Every failure becomes one sentence for the agent; the
 * sentence never holds a token, an address or text the server sent with the error.
 */
class ConnectionCaller
{
    public function __construct(private readonly ConnectionAccess $access, private readonly ConnectionClientFactory $clients, private readonly ConnectionCallLog $log) {}

    /**
     * Every call is logged here, before the first request is sent and completed after the answer, so each caller
     * (a thread, an automation check) leaves a row, also when the worker is killed in the middle of the call.
     *
     * A call from a person's private conversation is logged without the person and the arguments: admins read this log.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function call(Connection $connection, ?User $user, string $tool, array $arguments, ?int $threadId = null, ?string $callId = null, bool $isPrivate = false): ConnectionAnswer
    {
        $row = $this->log->begin($connection, $isPrivate ? null : $user?->id, $threadId, $callId ?? (string) Str::uuid(), $tool, $isPrivate ? [] : $arguments);
        $started = microtime(true);
        $answer = $this->attempt($connection, $user, $tool, $arguments);
        $this->log->finish($row, $answer, (int) round((microtime(true) - $started) * 1000));
        $this->recordForAutomation($connection, $row, $threadId, $tool, $answer);

        return $answer;
    }

    /**
     * A call from the thread of an automation run is tied to the run, and a call that changed something shows in its ledger.
     * The detail is the logged input, which has its secrets removed already.
     */
    private function recordForAutomation(Connection $connection, ConnectionCall $row, ?int $threadId, string $tool, ConnectionAnswer $answer): void
    {
        $runId = $threadId === null ? null : Thread::query()->withoutGlobalScopes()->whereKey($threadId)->first()?->rootThread()->automation_run_id;
        $run = $runId === null ? null : AutomationRun::query()->find($runId);

        if ($run === null) {
            return;
        }

        $row->forceFill(['automation_run_id' => $run->id])->save();

        if ($answer->isError || app(ConnectionToolKind::class)->isRead($connection, $tool)) {
            return;
        }

        app(AutomationLedger::class)->record($run, AutomationEffectKind::ConnectionCall, 'connection', ConnectionToolKind::writeName($connection, $tool), ['connection' => $connection->name, 'tool' => $tool, 'input' => $row->input]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function attempt(Connection $connection, ?User $user, string $tool, array $arguments): ConnectionAnswer
    {
        $name = $connection->name;

        try {
            if (! $this->access->mayUse($user, $connection)) {
                return $this->failure('You may not use ' . $name . '.');
            }

            if (! $this->isToolAllowed($connection, $tool)) {
                return $this->failure('The tool ' . $tool . ' of ' . $name . ' is not allowed. Ask the person to allow it in Settings, Connections.');
            }

            $rateKey = 'connection-calls:' . $connection->id . ':' . ($user->id ?? 0);

            if (RateLimiter::tooManyAttempts($rateKey, (int) config('yak.connections.calls_per_minute'))) {
                return $this->failure('Too many calls to ' . $name . ' in a minute. Wait and try again.');
            }

            RateLimiter::hit($rateKey, 60);

            $result = $this->clients->for($connection, $user)->callTool($tool, $arguments);

            return new ConnectionAnswer($this->cut($result->text()), $result->isError, true);
        } catch (ConnectionNeedsSignIn|ConnectionRefused $exception) {
            return $this->failure($exception->getMessage());
        } catch (AuthorizationRequiredException) {
            $this->markBroken($connection, $user);

            return $this->failure($name . ' refused the sign-in. Sign in to it again.');
        } catch (Throwable $exception) {
            return $this->failure($this->sentenceFor($name, $exception));
        }
    }

    public function isToolAllowed(Connection $connection, string $tool): bool
    {
        return $connection->allowed_tools === null || Str::is($connection->allowed_tools, $tool);
    }

    private function sentenceFor(string $name, Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());

        return match (true) {
            str_contains($message, 'did not answer'), str_contains($message, 'timed out') => $name . ' did not answer in time.',
            str_contains($message, 'could not be reached') => 'Yak could not reach ' . $name . '.',
            str_contains($message, 'did not permit') => $name . ' did not permit this call. Your account may lack the right for it.',
            default => $name . ' answered with something that is not a tool answer.',
        };
    }

    private function markBroken(Connection $connection, ?User $user): void
    {
        $connection->credentials()->where('user_id', $connection->account_mode->value === 'personal' ? $user?->id : null)->update(['broken_at' => now()]);
    }

    private function cut(string $text): string
    {
        $limit = (int) config('yak.connections.max_text_bytes');

        return strlen($text) <= $limit ? $text : mb_strcut($text, 0, $limit) . "\n[Cut: the answer was longer than " . intdiv($limit, 1024) . ' KB.]';
    }

    private function failure(string $sentence): ConnectionAnswer
    {
        return new ConnectionAnswer($sentence, true);
    }
}
