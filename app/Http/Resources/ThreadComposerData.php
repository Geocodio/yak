<?php

namespace App\Http\Resources;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\TurnState;
use App\Models\ActionRun;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDraft;
use App\Models\ThreadRepository;
use App\Models\ThreadSession;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadReopener;
use App\Services\Threads\ThreadTurns;

/**
 * What the composer needs: whether it can send, the model in use, the models
 * to pick from, the number the next attachment label gets and the viewer's
 * own unsent reply.
 */
final class ThreadComposerData
{
    /** Blocks that cannot be waited out by typing; the others keep the message for later. */
    private const array DISABLING_BLOCKS = [
        ThreadBlockReason::AccountInvalid,
        ThreadBlockReason::AccountExpired,
        ThreadBlockReason::CredentialExposure,
        ThreadBlockReason::RestoreFailed,
        ThreadBlockReason::WaitingForRepository,
        ThreadBlockReason::RepositorySetupFailed,
        ThreadBlockReason::RepositoryBecamePublic,
    ];

    private const int SAVING_HOURS = 6;

    /** A close that is saving the work and stopping the sandbox pauses the composer until it finishes or fails. */
    private static function isClosing(Thread $thread): bool
    {
        return ActionRun::query()
            ->where('subject_type', $thread->getMorphClass())
            ->where('subject_id', $thread->id)
            ->where('kind', 'thread.close')
            ->where('status', 'pending')
            ->exists();
    }

    /**
     * @return array{state: 'idle'|'working'|'stopped'|'disabled_closed'|'legacy'|'disabled_computer'|'disabled_blocked'|'readonly', model: ?string, effort: ?string, models: list<array{family: string, latest: array{value: string, label: string, description: string, efforts: list<string>}, older: list<array{value: string, label: string, efforts: list<string>}>}>, accountName: ?string, nextAttachmentNumber: int, context: ?array{tokens: int, input: int, cacheRead: int, cacheCreation: int}, autoCompact: ?array{threshold: int|null, enabled: bool, model: string|null}, contextWindows: array<string, int>, turn: ?array{steps: int, limit: ?int, canAddSteps: bool, stepsToAdd: int, startedAt: string, isRunning: bool}, conflicts: ?array{rowId: int, number: int, base: string, state: 'none'|'waiting'|'fixing'|'pushing', since: ?string, canFix: bool}, savingSince: ?string, draft: string}
     */
    public static function for(Thread $thread, ?User $viewer): array
    {
        $state = match (true) {
            ! app(ThreadAccess::class)->canDrive($viewer, $thread) => 'readonly',
            $thread->is_legacy && ! $thread->isOpen() => 'legacy',
            ! $thread->isOpen() && app(ThreadReopener::class)->replyUntil($thread) === null, self::isClosing($thread) => 'disabled_closed',
            $thread->owner_side === ThreadOwnerSide::Device => 'disabled_computer',
            in_array($thread->blocked_reason, self::DISABLING_BLOCKS, true) => 'disabled_blocked',
            ThreadTurns::activeTurn($thread) !== null => 'working',
            self::isStopped($thread) => 'stopped',
            default => 'idle',
        };

        $taskIds = $thread->tasks()->pluck('id');
        $attachments = TaskAttachment::query()
            ->ofMessages()
            ->where(fn ($owned) => $owned
                ->whereIn('yak_task_id', $taskIds)
                ->orWhereIn('pending_steering_message_id', fn ($pending) => $pending->select('id')->from('pending_steering_messages')->whereIn('root_task_id', $taskIds)))
            ->count();

        $session = $thread->activeSession();

        return [
            'state' => $state,
            'model' => $thread->model,
            'effort' => $thread->effort,
            'models' => app(ClaudeModelCatalog::class)->families(),
            'accountName' => $thread->claudeAccount?->nameFor($viewer),
            'nextAttachmentNumber' => $attachments + 1,
            'context' => self::context($session),
            'autoCompact' => $session?->auto_compact,
            'contextWindows' => self::contextWindows(),
            'turn' => $state === 'working' ? self::turn($thread) : null,
            'conflicts' => self::conflicts($thread, in_array($state, ['idle', 'working', 'stopped'], true)),
            'savingSince' => self::savingSince($thread),
            'draft' => ThreadDraft::bodyFor($viewer, $thread),
        ];
    }

    /**
     * The active turn's steps so far, its step limit (a turn a person started has none), when it started and whether
     * it runs now rather than waiting for an account or a sandbox.
     *
     * @return array{steps: int, limit: ?int, canAddSteps: bool, stepsToAdd: int, startedAt: string, isRunning: bool}|null
     */
    public static function turn(Thread $thread): ?array
    {
        $run = ThreadTurns::activeTurn($thread);

        if ($run === null) {
            return null;
        }

        $hasLimit = RunawayGuard::hasTurnLimit($run);

        return [
            'steps' => (int) $run->getAttribute('assistant_turns'),
            'limit' => $hasLimit ? RunawayGuard::turnLimit($run) : null,
            'canAddSteps' => $hasLimit,
            'stepsToAdd' => (int) config('yak.max_turns'),
            'startedAt' => ($run->agent_started_at ?? $run->started_at)->toIso8601String(),
            'isRunning' => $run->turn_state === TurnState::Running,
        ];
    }

    /**
     * The end of the oldest turn whose changes still wait to be stored and pushed; null when all are.
     */
    private static function savingSince(Thread $thread): ?string
    {
        // A mark this old was left behind: its job got lost, or a worker of the release before this one, which knows no mark, ran it.
        return TaskRun::query()
            ->where('thread_id', $thread->id)
            ->where('saving_since', '>', now()->subHours(self::SAVING_HOURS))
            ->oldest('saving_since')
            ->first(['saving_since'])
            ?->saving_since
            ?->toIso8601String();
    }

    /**
     * The merge conflicts of the thread's pull request and how far their fix is; `none` when nobody works on them. A
     * fix under way comes before the conflicts of another pull request. `since` is when the push began.
     *
     * @return array{rowId: int, number: int, base: string, state: 'none'|'waiting'|'fixing'|'pushing', since: ?string, canFix: bool}|null
     */
    private static function conflicts(Thread $thread, bool $canDrive): ?array
    {
        $rows = $thread->repositories->filter(fn (ThreadRepository $row): bool => $row->pull_request_state === 'open' && $row->pull_request_number !== null && $row->isChangesRepo()
            && ($row->pull_request_mergeable_state === 'dirty' || $row->conflict_fix_state !== null));
        $found = null;

        foreach ($rows as $row) {
            $state = $row->conflict_fix_state?->isWaiting() === true ? 'waiting' : ConflictFixes::progressOf($row) ?? 'none';

            if ($state === 'none' && $row->pull_request_mergeable_state !== 'dirty') {
                continue;
            }

            $one = [
                'rowId' => $row->id,
                'number' => (int) $row->pull_request_number,
                'base' => app(ConflictFixes::class)->baseOf($row),
                'state' => $state,
                'since' => $state === 'pushing' ? TaskRun::query()->find($row->conflict_fix_run_id)?->finished_at?->toIso8601String() : null,
                'canFix' => $canDrive && $state === 'none',
            ];

            if ($state === 'fixing' || $state === 'pushing') {
                return $one;
            }

            $found = $found === null || ($found['state'] === 'none' && $state === 'waiting') ? $one : $found;
        }

        return $found;
    }

    /**
     * Whether the head task stopped without a pull request, so a message retries it with the message as a note.
     */
    private static function isStopped(Thread $thread): bool
    {
        $head = $thread->headTask();

        return $head !== null && StoppedTaskReplies::appliesTo($head);
    }

    /**
     * What the thread's current session holds, as of its latest assistant message.
     *
     * @return array{tokens: int, input: int, cacheRead: int, cacheCreation: int}|null
     */
    private static function context(?ThreadSession $session): ?array
    {
        $usage = $session?->context_usage;

        return $usage === null ? null : ['tokens' => array_sum($usage)] + $usage;
    }

    /**
     * Window size by model id and family alias, plus `default` for a thread with no model. The page
     * measures the session against the model the composer has selected, which can differ from the
     * session's.
     *
     * @return array<string, int>
     */
    private static function contextWindows(): array
    {
        $catalog = app(ClaudeModelCatalog::class);
        $default = (int) config('claude-accounts.default_context_window');
        $configured = (array) config('claude-accounts.context_windows');
        $windows = ['default' => $default];

        foreach ([...ClaudeModelCatalog::FAMILIES, ...array_column($catalog->entries(), 'id')] as $model) {
            $windows[$model] = (int) ($configured[$catalog->resolve($model)] ?? $default);
        }

        return $windows;
    }
}
