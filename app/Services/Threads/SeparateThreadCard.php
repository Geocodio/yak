<?php

namespace App\Services\Threads;

use App\DataTransferObjects\PendingExistingWork;
use App\Enums\ThreadBlockReason;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;

/**
 * The card of a separate thread in the conversation of the thread that started it: a stored `separate_thread` event,
 * and the page keeps the latest one per key. The stored event names the new thread by its internal id only; each
 * reader gets its title and link when they can see that thread right now.
 */
class SeparateThreadCard
{
    public const string EVENT = 'separate_thread';

    public function __construct(private readonly ThreadEventPublisher $events) {}

    /**
     * @param  'starting'|'started'  $state
     * @param  list<string>  $missing  the files that could not come along, each with its reason
     * @param  list<string>  $names  the files still to copy, for a start that has to be recovered; no reader gets them
     * @param  PendingExistingWork|null  $continues  what the thread continues, for the same recovery; no reader gets it
     */
    public function publish(Thread $from, Thread $started, string $state, int $files, array $missing = [], array $names = [], ?PendingExistingWork $continues = null): void
    {
        $this->events->append($from->id, self::EVENT, ['threadId' => $started->id, 'state' => $state, 'files' => $files, 'missing' => $missing, 'names' => $names, 'pullRequest' => $continues?->pullRequest, 'branch' => $continues?->branch]);
    }

    /**
     * What a separate thread that still waits for its files starts with, or null when it does not wait for a copy.
     *
     * @return array{names: list<string>, pullRequest: int|null, branch: string|null}|null
     */
    public static function waitingStart(int $fromThreadId, int $startedThreadId): ?array
    {
        $card = self::latest($fromThreadId, $startedThreadId);

        return ($card['state'] ?? null) === 'starting' ? ['names' => $card['names'] ?? [], 'pullRequest' => $card['pullRequest'] ?? null, 'branch' => $card['branch'] ?? null] : null;
    }

    /**
     * Sends the card again when the new thread changed, because an open page reads it only when it is sent.
     */
    public function refresh(Thread $started): void
    {
        $fromThreadId = $started->tasks()->withoutGlobalScopes()->oldest('id')->first()?->startedFromThreadId();
        $card = $fromThreadId === null ? null : self::latest($fromThreadId, $started->id);

        if ($card !== null) {
            $this->events->append((int) $fromThreadId, self::EVENT, $card);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function latest(int $fromThreadId, int $startedThreadId): ?array
    {
        return ThreadEvent::query()->where('thread_id', $fromThreadId)->where('type', self::EVENT)->where('payload->threadId', $startedThreadId)->latest('sequence')->first()?->payload;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{key: string, state: string, files: int, missing: list<string>, thread: array{id: string, title: string, repo: ?string, visibility: string, isWaitingForRepository: bool}|null}
     */
    public static function forViewer(array $data, ?User $viewer): array
    {
        $thread = Thread::query()->withoutGlobalScopes()->find((int) $data['threadId']);
        $isVisible = $thread !== null && app(ThreadAccess::class)->canSee($viewer, $thread);

        return [
            'key' => (string) $data['threadId'],
            'state' => $data['state'],
            'files' => $isVisible ? $data['files'] : 0,
            'missing' => $isVisible ? $data['missing'] : [],
            'thread' => $isVisible ? [
                'id' => (string) $thread->public_id,
                'title' => $thread->title !== '' ? $thread->title : $thread->name,
                'repo' => $thread->hasRepository() ? $thread->repo : null,
                'visibility' => $thread->visibility->value,
                'isWaitingForRepository' => $thread->blocked_reason === ThreadBlockReason::WaitingForRepository,
            ] : null,
        ];
    }
}
