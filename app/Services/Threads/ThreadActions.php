<?php

namespace App\Services\Threads;

use App\Http\Resources\PersonRefData;
use App\Mcp\ToolAttribution;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Publishes the stored `action` thread event that says who stopped Claude or changed the queue, and for whom. The
 * actor joins the thread's people first: the first act of a second person leaves their name, and a thread with one
 * person stores no action. `resources/js/types/thread-events.ts` lists the kinds.
 */
class ThreadActions
{
    private const TEXT_LENGTH = 80;

    public function __construct(private readonly ThreadEventPublisher $publisher, private readonly ThreadParticipants $participants) {}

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
     * A line about something Yak did by itself, also in a thread with one person. `$from` is what it was before.
     */
    public function recordByYak(Thread $thread, string $kind, ?string $text, ?string $from = null): void
    {
        DB::afterCommit(fn () => $this->publisher->append($thread->id, 'action', [
            'kind' => $kind,
            'actor' => PersonRefData::for($thread, null, 'Yak'),
            'forPerson' => null,
            'text' => $text,
            ...$from === null ? [] : ['from' => $from],
        ]));
    }

    /**
     * Nothing is recorded for a null actor, nor, unless a tool did it or `isAlwaysShown` is set, while only one person has acted in the
     * thread. Inside a transaction the action waits for the commit.
     *
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string, from?: string, via?: array{source: string, threadId?: int}, isAlwaysShown?: bool}  $extra
     */
    public function record(Thread $thread, string $kind, ?User $actor, array $extra = []): void
    {
        if ($actor !== null) {
            $scopedVia = isset($extra['via']) ? null : ToolAttribution::scopedVia($thread);
            $extra = $scopedVia === null ? $extra : [...$extra, 'via' => $scopedVia];
            DB::afterCommit(fn () => $this->recordNow($thread, $kind, $actor, $extra));
        }
    }

    /**
     * @param  array{forUser?: ?User, forName?: ?string, text?: ?string, from?: string, via?: array{source: string, threadId?: int}, isAlwaysShown?: bool}  $extra
     */
    private function recordNow(Thread $thread, string $kind, User $actor, array $extra): void
    {
        $this->participants->recordQuietly($thread, $actor);

        // An action that a tool did leaves its line with where it came from, also while only one person has acted.
        if (! isset($extra['via']) && ! ($extra['isAlwaysShown'] ?? false) && ! $this->hasSharedWork($thread)) {
            return;
        }

        $actorRef = PersonRefData::for($thread, $actor);

        if ($actorRef === null) {
            return;
        }

        $text = $extra['text'] ?? null;

        $this->publisher->append($thread->id, 'action', [
            'kind' => $kind,
            'actor' => $actorRef,
            'forPerson' => PersonRefData::for($thread, $extra['forUser'] ?? null, $extra['forName'] ?? null),
            'text' => $text === null ? null : Str::limit($text, self::TEXT_LENGTH, ''),
            ...isset($extra['from']) ? ['from' => Str::limit($extra['from'], self::TEXT_LENGTH, '')] : [],
            ...isset($extra['via']) ? ['via' => $extra['via']] : [],
        ]);
    }
}
