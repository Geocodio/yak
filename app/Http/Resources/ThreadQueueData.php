<?php

namespace App\Http\Resources;

use App\Enums\QueuePauseReason;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnMessageKind;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;

/**
 * Web only: the queue above the composer. It is null while no request waits, and then costs no query: every
 * fact comes from the already-loaded queued rows or from a fixed number of reads.
 *
 * @phpstan-type PersonRef array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
 * @phpstan-type Queue array{state: 'working'|'paused'|'waiting', workingFor: ?array{person: ?PersonRef, text: string}, hasAgentsRunning: bool, pause: ?array{reason: 'stopped'|'failed'|'blocked'|'decision', label: string, by: ?PersonRef, at: ?string, canResume: bool}, canResume: bool, accountNote: ?string}
 */
final class ThreadQueueData
{
    /**
     * @param  list<array<string, mixed>>  $queued  {@see ThreadQueuedMessagesData::for()}
     * @return Queue|null
     */
    public static function for(Thread $thread, User $viewer, array $queued): ?array
    {
        $requests = array_values(array_filter($queued, fn (array $row): bool => ($row['mode'] ?? null) === 'queue' && ! in_array($row['source'] ?? null, PendingSteeringMessage::YAK_SOURCES, true)));

        if ($requests === []) {
            return null;
        }

        $pause = self::pause($thread, $viewer);
        $turn = ThreadTurns::activeTurn($thread);
        $state = $pause !== null ? 'paused' : ($turn !== null ? 'working' : 'waiting');

        return [
            'state' => $state,
            'workingFor' => $turn === null ? null : self::workingFor($thread, $turn),
            'hasAgentsRunning' => ThreadAgent::hasRunning($thread->id),
            'pause' => $pause,
            // A request that waits while nothing runs and nothing holds the queue can be started by hand.
            'canResume' => $state === 'waiting' && app(ThreadAccess::class)->canDrive($viewer, $thread),
            'accountNote' => self::accountNote($thread, $viewer, $requests),
        ];
    }

    /**
     * Who the running turn is for and what it was asked: the turn's prompt row, else its first drained message that
     * Yak did not write itself. A turn that reads Yak's own text between threads says what that text is.
     *
     * @return array{person: ?PersonRef, text: string}
     */
    private static function workingFor(Thread $thread, TaskRun $turn): array
    {
        $messages = ThreadTurnMessage::query()->where('task_run_id', $turn->id)->orderBy('id')->get(['kind', 'text', 'author_user_id', 'author_name', 'source']);
        $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->kind === TurnMessageKind::Prompt);
        $asked = TurnRequester::requestMessageOf($messages);
        $text = TurnRequester::stackLineOf($messages) ?? (string) strtok((string) ($asked->text ?? ''), "\n");
        $person = null;

        if ($thread->hasSharedWork() && $prompt !== null && ($prompt->author_user_id !== null || filled($prompt->author_name))) {
            $user = $prompt->author_user_id === null ? null : User::query()->find($prompt->author_user_id);
            $person = PersonRefData::for($thread, $user, $prompt->author_name, $prompt->author_user_id);
        }

        return ['person' => $person, 'text' => $text];
    }

    /**
     * @return array{reason: 'stopped'|'failed'|'blocked'|'decision', label: string, by: ?PersonRef, at: ?string, canResume: bool}|null
     */
    private static function pause(Thread $thread, User $viewer): ?array
    {
        if ($thread->blocked_reason !== null) {
            return ['reason' => 'blocked', 'label' => self::blockLabel($thread->blocked_reason), 'by' => null, 'at' => $thread->blocked_at?->toIso8601String(), 'canResume' => false];
        }

        if ($thread->queue_paused_reason === null) {
            return null;
        }

        $by = $thread->queue_paused_by_user_id === null || ! $thread->hasSharedWork() ? null : PersonRefData::for($thread, $thread->queuePausedBy);
        if ($thread->queue_paused_reason === QueuePauseReason::Decision) {
            return ['reason' => 'decision', 'label' => 'Paused: waiting for a decision', 'by' => $by, 'at' => $thread->queue_paused_at?->toIso8601String(), 'canResume' => false];
        }

        $isFailure = $thread->queue_paused_reason === QueuePauseReason::Failed;

        return [
            'reason' => $isFailure ? 'failed' : 'stopped',
            'label' => $isFailure ? 'Paused: the last turn failed' : ($by === null ? 'Paused' : "Paused by {$by['firstName']}"),
            'by' => $by,
            'at' => $thread->queue_paused_at?->toIso8601String(),
            'canResume' => app(ThreadAccess::class)->canDrive($viewer, $thread),
        ];
    }

    private static function blockLabel(ThreadBlockReason $reason): string
    {
        return match ($reason) {
            ThreadBlockReason::UsageLimit => 'Paused: usage limit',
            ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired => 'Paused: the Claude account needs attention',
            ThreadBlockReason::WaitingForSandbox, ThreadBlockReason::RestoreFailed => 'Paused: waiting for a sandbox',
            ThreadBlockReason::ServerUnreachable => 'Paused: the server of the sandbox does not answer',
            ThreadBlockReason::WaitingForAccount => 'Paused: waiting for an account slot',
            ThreadBlockReason::WaitingForRepository, ThreadBlockReason::RepositorySetupFailed => 'Paused: the repository is not ready',
            ThreadBlockReason::CredentialExposure => 'Paused: blocked',
            ThreadBlockReason::RepositoryBecamePublic => 'Stopped: the repository is public now',
        };
    }

    /**
     * Whose account runs the requests, said once: while a request from someone other than the account's owner
     * waits and no earlier run of the thread was for such a person.
     *
     * @param  list<array<string, mixed>>  $requests
     */
    private static function accountNote(Thread $thread, User $viewer, array $requests): ?string
    {
        if (! $thread->hasSharedWork() || $thread->claude_account_id === null) {
            return null;
        }

        $account = ClaudeAccount::query()->with('owner')->find($thread->claude_account_id);

        if ($account === null) {
            return null;
        }

        $hasOtherRequester = array_filter($requests, fn (array $row): bool => ($row['author']['id'] ?? null) !== $account->owner_user_id) !== [];

        if (! $hasOtherRequester || TaskRun::query()->where('thread_id', $thread->id)->whereNotNull('driver_user_id')->where('driver_user_id', '!=', $account->owner_user_id ?? 0)->exists()) {
            return null;
        }

        if ($account->owner_user_id === $viewer->id) {
            return 'Runs on your Claude account. Requests from everyone use it.';
        }

        if ($account->owner === null) {
            return 'Runs on a shared Claude account.';
        }

        return 'Runs on ' . explode(' ', trim($account->owner->name))[0] . "'s Claude account. Requests from everyone use it.";
    }
}
