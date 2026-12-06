<?php

namespace App\Services\Threads;

use App\Http\Resources\PersonRefData;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Publishes the stored `action` thread event that says who stopped Claude or changed the
 * queue, and for whom. Call it after the changing transaction has committed and the actor
 * was recorded as a participant: a thread with one person stores no action. The kinds are `turn.stopped`,
 * `queue.removed`, `queue.steered`, `queue.queued`, `queue.resumed` and `queue.reordered`.
 */
class ThreadActions
{
    private const TEXT_LENGTH = 80;

    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /**
     * Nothing is recorded for a null actor or while only one person has acted in the thread.
     *
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string}  $extra
     */
    public function record(Thread $thread, string $kind, ?User $actor, array $extra = []): void
    {
        $sharedAt = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->value('shared_work_started_at');

        if ($sharedAt === null) {
            return;
        }

        $thread->setAttribute('shared_work_started_at', $sharedAt);
        $thread->syncOriginalAttribute('shared_work_started_at');

        $actorRef = PersonRefData::for($thread, $actor);

        if ($actor === null || $actorRef === null) {
            return;
        }

        $text = $extra['text'] ?? null;

        $this->publisher->append($thread->id, 'action', [
            'kind' => $kind,
            'actor' => $actorRef,
            'forPerson' => PersonRefData::for($thread, $extra['forUser'] ?? null, $extra['forName'] ?? null),
            'text' => $text === null ? null : Str::limit($text, self::TEXT_LENGTH, ''),
        ]);
    }
}
