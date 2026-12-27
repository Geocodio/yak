<?php

namespace App\Services\Threads;

use App\Enums\ThreadBlockReason;
use App\Models\Thread;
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
     */
    public function publish(Thread $from, Thread $started, string $state, int $files, array $missing = []): void
    {
        $this->events->append($from->id, self::EVENT, ['threadId' => $started->id, 'state' => $state, 'files' => $files, 'missing' => $missing]);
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
