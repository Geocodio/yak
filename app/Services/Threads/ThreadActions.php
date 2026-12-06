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
 * `queue.removed`, `queue.steered`, `queue.queued`, `queue.resumed`, `queue.reordered` and `queue.started`.
 */
class ThreadActions
{
    private const TEXT_LENGTH = 80;

    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /**
     * Whether a second person has worked in the thread. Read fresh, and set on `$thread`, so a person alone gets no
     * action, handover or push.
     */
    public function hasSharedWork(Thread $thread): bool
    {
        $sharedAt = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->value('shared_work_started_at');

        if ($sharedAt === null) {
            return false;
        }

        $thread->setAttribute('shared_work_started_at', $sharedAt);
        $thread->syncOriginalAttribute('shared_work_started_at');

        return true;
    }

    /**
     * The handover line: Claude started the next waiting request, which waited `$waitedSeconds`. The requester may
     * be a sender without an account, known by name. `$note` says why the queue resumed by itself.
     */
    public function recordHandover(Thread $thread, ?User $requester, ?string $requesterName, int $waitedSeconds, ?string $note): void
    {
        if (! $this->hasSharedWork($thread)) {
            return;
        }

        $requesterRef = PersonRefData::for($thread, $requester, $requesterName);

        if ($requesterRef === null) {
            return;
        }

        $this->publisher->append($thread->id, 'action', [
            'kind' => 'queue.started',
            'actor' => $requesterRef,
            'forPerson' => null,
            'text' => $note,
            'waitedSeconds' => max(0, $waitedSeconds),
        ]);
    }

    /**
     * Nothing is recorded for a null actor or while only one person has acted in the thread.
     *
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string}  $extra
     */
    public function record(Thread $thread, string $kind, ?User $actor, array $extra = []): void
    {
        if (! $this->hasSharedWork($thread)) {
            return;
        }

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
