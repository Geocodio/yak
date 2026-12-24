<?php

namespace App\Services\Threads\Repos;

use App\DataTransferObjects\TurnSpeaker;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Devices\ShortLockWait;
use App\Services\Stacks\StackText;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;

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

    /** One text per card: the key names the card that was waiting. */
    private const string SEND_KEY = 'repository-connected-';

    public function __construct(
        private readonly RepositoryAccess $access,
        private readonly RepositoryCardPublisher $cards,
        private readonly ThreadTurns $turns,
        private readonly QueuedMessageRunner $queue,
        private readonly ActiveRequester $requesters,
        private readonly ThreadAccess $threadAccess,
    ) {}

    /**
     * Continues every thread whose newest card for this repository says Yak could not reach it, once a fresh check
     * finds the repository reachable: a card whose GitHub app is still missing keeps waiting.
     * A failure in one thread is reported and the next thread is continued.
     */
    public function continueWaiting(Repository $repository): void
    {
        if (! $this->access->check($repository->slug)->allowed) {
            return;
        }

        $names = array_values(array_unique(array_filter([$repository->slug, $repository->github_full_name])));
        $lowered = array_map(mb_strtolower(...), $names);

        $placeholders = implode(', ', array_fill(0, count($lowered), '?'));
        $repoPath = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? "lower(json_unquote(json_extract(payload, '\$.repo')))"
            : "lower(json_extract(payload, '\$.repo'))";

        $threadIds = ThreadEvent::query()
            ->where('type', 'repository')
            ->where('payload->state', 'no_access')
            ->where('created_at', '>', now()->subDays(self::WAIT_DAYS))
            ->whereRaw("{$repoPath} in ({$placeholders})", $lowered)
            ->distinct()
            ->pluck('thread_id');

        foreach ($threadIds as $threadId) {
            $thread = Thread::query()->withoutGlobalScopes()->whereKey($threadId)->first();

            if ($thread === null) {
                continue;
            }

            foreach ($names as $name) {
                rescue(fn () => $this->continueThread($thread, $name));
            }
        }
    }

    /** Whether a waiting request is the text that goes on with a thread after a repository was connected. */
    public static function isFor(PendingSteeringMessage $request): bool
    {
        return $request->source === PendingSteeringMessage::STACK_SOURCE && str_starts_with((string) $request->send_key, self::SEND_KEY);
    }

    /**
     * Does nothing unless the newest card for the repository in this thread says Yak could not reach it, so a thread
     * is continued once however often this runs. The card also stays as it is while somebody who asked cannot open the
     * repository: "connected" would tell them that it is on Yak, and Yak could not bring it in.
     */
    public function continueThread(Thread $thread, string $slug): void
    {
        if ($this->access->refusalForThread($thread, $slug) !== null) {
            return;
        }

        $person = $this->requesters->ofLastTurn($thread);
        $person = $person !== null && $this->threadAccess->canDrive($person, $thread) ? $person : null;
        $active = null;
        $waiting = null;
        $request = null;

        // The thread row is locked while the newest card is read and the text is queued, so two callers continue it once.
        try {
            ShortLockWait::threadTransaction(function () use ($thread, $slug, $person, &$active, &$waiting, &$request): void {
                DB::table('threads')->where('id', $thread->id)->lockForUpdate()->value('id');

                $event = $this->cards->latestEvent($thread->id, $slug);
                $card = $event?->payload;

                if ($event === null || ($card['state'] ?? null) !== 'no_access' || ! isset($card['cause']) || ! $thread->isOpen() || $thread->headTask() === null || ! $thread->hasRepository()) {
                    return;
                }

                $active = ThreadTurns::activeTurn($thread);
                $waiting = PendingSteeringMessage::queuedRequestsFor($thread)->get();
                $request = $this->turns->steer($thread, StackText::repositoryConnected((string) $card['repo']), null, null, source: PendingSteeringMessage::STACK_SOURCE, sendKey: self::SEND_KEY . $event->id, isQueueOnly: true, author: TurnSpeaker::betweenThreads($person));
                $this->cards->publishConnected($thread->id, (string) $card['repo']);
            });
        } catch (ThreadNotOwnedByYak) {
            return;
        }

        // A paused or blocked thread keeps the text waiting until it goes on, and a message that waits goes first.
        if ($request !== null && $active === null && $waiting?->isEmpty() !== false) {
            $this->queue->startNext($thread, requestId: $request->id);
        }
    }
}
