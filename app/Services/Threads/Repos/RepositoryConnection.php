<?php

namespace App\Services\Threads\Repos;

use App\DataTransferObjects\TurnSpeaker;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Stacks\StackText;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

/**
 * Goes on with a thread whose request needed a repository Yak could not reach, once that repository is connected:
 * the card collapses to a connected row and Yak starts a turn with a short text of its own. The turn runs in the name
 * of the person whose request the last turn served, when that person may still write in the thread. The text waits
 * behind a running turn and the messages that queue, like the text that follows a connection card.
 */
class RepositoryConnection
{
    /** How long a card waits for its repository before the thread stops counting on it. */
    private const int WAIT_DAYS = 30;

    public function __construct(
        private readonly RepositoryCardPublisher $cards,
        private readonly ThreadTurns $turns,
        private readonly QueuedMessageRunner $queue,
        private readonly ActiveRequester $requesters,
        private readonly ThreadAccess $threadAccess,
    ) {}

    /**
     * Continues every thread whose newest card for this repository says Yak could not reach it.
     */
    public function continueWaiting(Repository $repository): void
    {
        $names = array_values(array_unique(array_filter([$repository->slug, $repository->github_full_name])));
        $lowered = array_map(mb_strtolower(...), $names);

        $threadIds = ThreadEvent::query()
            ->where('type', 'repository')
            ->where('payload->state', 'no_access')
            ->where('created_at', '>', now()->subDays(self::WAIT_DAYS))
            ->get(['thread_id', 'payload'])
            ->filter(fn (ThreadEvent $event): bool => in_array(mb_strtolower((string) ($event->payload['repo'] ?? '')), $lowered, true))
            ->pluck('thread_id')
            ->unique();

        foreach ($threadIds as $threadId) {
            $thread = Thread::query()->withoutGlobalScopes()->whereKey($threadId)->first();

            if ($thread === null) {
                continue;
            }

            foreach ($names as $name) {
                $this->continueThread($thread, $name);
            }
        }
    }

    /**
     * Does nothing unless the newest card for the repository in this thread says Yak could not reach it, so a thread
     * is continued once however often this runs.
     */
    public function continueThread(Thread $thread, string $slug): void
    {
        $card = $this->cards->latest($thread->id, $slug);

        if (($card['state'] ?? null) !== 'no_access' || ! $thread->isOpen() || $thread->headTask() === null || ! $thread->hasRepository()) {
            return;
        }

        $this->cards->publishConnected($thread->id, (string) $card['repo']);

        $person = $this->requesters->ofLastTurn($thread);
        $person = $person !== null && $this->threadAccess->canDrive($person, $thread) ? $person : null;
        $active = ThreadTurns::activeTurn($thread);
        $waiting = PendingSteeringMessage::queuedRequestsFor($thread)->get();

        try {
            $request = $this->turns->steer($thread, StackText::repositoryConnected((string) $card['repo']), null, null, source: PendingSteeringMessage::STACK_SOURCE, sendKey: 'repository-connected-' . Str::random(12), isQueueOnly: true, author: TurnSpeaker::betweenThreads($person));
        } catch (ThreadNotOwnedByYak) {
            return;
        }

        // A paused or blocked thread keeps the text waiting until it goes on, and a message that waits goes first.
        if ($active === null && $waiting->isEmpty()) {
            $this->queue->startNext($thread, requestId: $request->id);
        }
    }
}
