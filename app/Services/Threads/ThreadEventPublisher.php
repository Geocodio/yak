<?php

namespace App\Services\Threads;

use App\Events\ThreadEventBroadcast;
use App\Models\Thread;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Support\SecretRedactor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Allocates a per-thread sequence for every realtime event, stores finished ones in
 * `thread_events` (the source of truth), mirrors all of them into the Redis window and
 * broadcasts them. A failed broadcast is reported; browsers catch up over HTTP.
 *
 * Event types: entry, delta, stream.reset, block.cut, turn, thread, message.state, diff.updated, child, repository, api_requests.card (the kept API requests of one turn; the page keeps the latest per turn), question, hold (`{open: bool}`: a step held for an answer appeared or went away, clients refetch), action, comment, agent.started, agent.progress (live only), agent.finished, notes.changed (live only), api_requests.changed (live only, no content: a page reads its API requests again), decision (the whole record of one decision, replaced by id), separate_thread (the card of a thread that Claude started with create_thread, replaced by its key, see SeparateThreadCard), setup (a step of a thread's first setup began, see ThreadSetupSignals).
 */
class ThreadEventPublisher
{
    /** @var array<int, array{sequence: int, threadId: int, type: string, data: array<string, mixed>, createdAt: CarbonImmutable}> */
    private array $queue = [];

    private int $nextQueueId = 0;

    public function __construct(
        private readonly ThreadEventWindow $window,
        private readonly DeltaBatcher $batcher,
        private readonly ThreadEventProjector $projector,
    ) {}

    /**
     * Records an event inside the caller's transaction (which holds the thread row lock), then
     * call flush() after commit. A rolled back transaction drops the event.
     *
     * @param  array<string, mixed>  $data
     * @return array{sequence: int, type: string, data: array<string, mixed>, createdAt: string}
     */
    public function record(int $lockedThreadId, string $type, array $data, bool $isStored = true): array
    {
        $current = (int) DB::table('threads')->where('id', $lockedThreadId)->lockForUpdate()->value('event_sequence');
        $sequence = $current + 1;
        $createdAt = CarbonImmutable::now();

        DB::table('threads')->where('id', $lockedThreadId)->update(['event_sequence' => $sequence]);

        if ($isStored) {
            DB::table('thread_events')->insert([
                'thread_id' => $lockedThreadId,
                'sequence' => $sequence,
                'type' => $type,
                'payload' => json_encode($data, JSON_THROW_ON_ERROR),
                'created_at' => $createdAt,
            ]);
        }

        $queueId = $this->nextQueueId++;
        $this->queue[$queueId] = [
            'sequence' => $sequence,
            'threadId' => $lockedThreadId,
            'type' => $type,
            'data' => $data,
            'createdAt' => $createdAt,
        ];

        DB::afterRollBack(function () use ($queueId): void {
            unset($this->queue[$queueId]);
        });

        return ['sequence' => $sequence, 'type' => $type, 'data' => $data, 'createdAt' => $createdAt->toIso8601String()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sequence: int, type: string, data: array<string, mixed>, createdAt: string}
     */
    public function append(int $threadId, string $type, array $data, bool $isStored = true): array
    {
        $event = DB::transaction(fn (): array => $this->record($threadId, $type, $data, $isStored));

        $this->flush();

        return $event;
    }

    /**
     * @return array{sequence: int, type: string, data: array<string, mixed>, createdAt: string}
     */
    public function recordThreadState(int $lockedThreadId, bool $withShowKey = false): array
    {
        // Lock before reading the state: on MariaDB a plain read first fixes the snapshot, and the lock in record() then fails with 1020 once another event bumped the row.
        DB::table('threads')->where('id', $lockedThreadId)->lockForUpdate()->value('id');

        return $this->record($lockedThreadId, 'thread', $this->threadState($lockedThreadId, $withShowKey));
    }

    /**
     * @return array{sequence: int, type: string, data: array<string, mixed>, createdAt: string}
     */
    public function appendThreadState(int $threadId, bool $withShowKey = false): array
    {
        $event = DB::transaction(fn (): array => $this->recordThreadState($threadId, $withShowKey));

        $this->flush();

        return $event;
    }

    /**
     * Appends every batch whose 50 ms window has passed as a non-stored delta event.
     */
    public function flushDueDeltas(): void
    {
        $this->appendDeltas($this->batcher->due(now()->getTimestampMs() / 1000));
    }

    /**
     * @param  list<array{threadId: int, blockKey: string, kind: string, text: string, offset: int, startedAt?: string}>  $deltas
     */
    public function appendDeltas(array $deltas): void
    {
        foreach ($deltas as $delta) {
            $this->append($delta['threadId'], 'delta', [
                'blockKey' => $delta['blockKey'],
                'kind' => $delta['kind'],
                'text' => $delta['text'],
                'offset' => $delta['offset'],
                ...(isset($delta['startedAt']) ? ['startedAt' => $delta['startedAt']] : []),
            ], isStored: false);
        }
    }

    /**
     * Ends the thread's stream once its turn is over, however it ended: sends the buffered deltas,
     * stores the text of every block that streamed but never got its assistant line as a cut-off
     * entry, and drops the stream state.
     */
    public function endStream(int $threadId): void
    {
        $this->appendDeltas($this->batcher->takeThread($threadId));

        foreach ($this->batcher->takeUnfinishedBlocks($threadId) as $block) {
            $this->append($threadId, 'entry', $this->projector->withHtml([
                'role' => 'assistant',
                'messageId' => $block['messageId'],
                'blockIndex' => $block['blockIndex'],
                'startedAt' => $block['startedAt'],
                'cutOff' => true,
                'cutReason' => 'restarted',
                'blocks' => [['type' => $block['kind'], 'text' => SecretRedactor::redact($block['text'])]],
            ]));
        }

        $this->batcher->closeThread($threadId);
    }

    public function flush(): void
    {
        $events = $this->queue;
        $this->queue = [];
        $publicIds = [];

        foreach ($events as $event) {
            try {
                $this->window->push($event['threadId'], $event['sequence'], $event['type'], $event['data'], $event['createdAt']);
            } catch (Throwable $exception) {
                report($exception);
            }

            try {
                broadcast(new ThreadEventBroadcast(
                    $event['threadId'],
                    $event['sequence'],
                    $event['type'],
                    $event['data'],
                    $event['createdAt']->toIso8601String(),
                    $publicIds[$event['threadId']] ??= Thread::publicIdForKey($event['threadId']),
                ));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @return array{status: string, sandboxState: string, runnerState: string, blockedReason: string|null, pullRequestOpening: 'opening'|'failed'|null, ownerSide: string, showKey?: string}
     */
    private function threadState(int $threadId, bool $withShowKey): array
    {
        $thread = Thread::withoutGlobalScopes()->findOrFail($threadId);

        $state = [
            'status' => $thread->status->value,
            'sandboxState' => $thread->sandbox_state->value,
            'runnerState' => $thread->runner_state->value,
            'blockedReason' => $thread->blocked_reason?->value,
            'pullRequestOpening' => app(PullRequestOpening::class)->flag($threadId),
            'ownerSide' => $thread->owner_side->value,
        ];

        if ($withShowKey) {
            $state['showKey'] = ThreadShowChanged::key($threadId);
        }

        return $state;
    }
}
