<?php

namespace App\Services\Threads;

use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Catch-up reads of a thread's events for the web and the app: the Redis window when it covers the range,
 * the database otherwise, and the database too when Redis fails.
 */
class ThreadEventFeed
{
    public function __construct(private readonly ThreadEventWindow $window, private readonly ThreadEventProjector $projector, private readonly ActionVia $actionVia) {}

    /**
     * @param  ?int  $before  leaves out this event and every later one, so a client can load a long history in parts side by side
     * @return array{events: list<array{sequence: int, type: string, data: array<string, mixed>|object, createdAt: string}>, latestSequence: int, source: 'window'|'database'}
     */
    public function since(Thread $thread, int $after, int $limit, ?User $viewer = null, ?int $before = null): array
    {
        try {
            $window = $this->window->since($thread->id, $after, $limit, $before);
        } catch (Throwable $exception) {
            report($exception);
            $window = null;
        }

        $source = 'window';
        $events = $window === null ? null : array_map(fn (array $event): array => [...$event, 'data' => $this->objectWhenEmpty($this->actionVia->forViewer($event['type'], $event['data'], $viewer))], $window['events']);
        // The window's own newest sequence is what a catch-up may call latest: the database can already hold an
        // event whose commit has not reached the window yet, and a client told to skip to it would never see it.
        $latestSequence = $window['newestSequence'] ?? 0;

        if ($events === null) {
            $source = 'database';
            $latestSequence = (int) Thread::withoutGlobalScopes()->whereKey($thread->id)->value('event_sequence');
            $events = array_values(ThreadEvent::query()
                ->where('thread_id', $thread->id)
                ->where('sequence', '>', $after)
                ->when($before !== null, fn (Builder $events) => $events->where('sequence', '<', $before))
                ->orderBy('sequence')
                ->limit($limit)
                ->get()
                ->map(fn (ThreadEvent $event): array => $this->shape($event, $viewer))
                ->all());
        }

        return [
            'events' => $events,
            'latestSequence' => $latestSequence,
            'source' => $source,
        ];
    }

    /**
     * @return array{sequence: int, type: string, data: array<string, mixed>|object, createdAt: string}
     */
    public function one(Thread $thread, int $sequence, ?User $viewer = null): array
    {
        return $this->shape(ThreadEvent::query()->where('thread_id', $thread->id)->where('sequence', $sequence)->firstOrFail(), $viewer);
    }

    /**
     * @return array{sequence: int, type: string, data: array<string, mixed>|object, createdAt: string}
     */
    private function shape(ThreadEvent $event, ?User $viewer): array
    {
        return [
            'sequence' => $event->sequence,
            'type' => $event->type,
            // An event without fields is an empty JSON object, never an array.
            'data' => $this->objectWhenEmpty($event->type === 'entry' ? $this->projector->withHtml($event->payload) : $this->actionVia->forViewer($event->type, $event->payload, $viewer)),
            'createdAt' => $event->created_at->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|object
     */
    private function objectWhenEmpty(array $data): array|object
    {
        return $data === [] ? (object) [] : $data;
    }
}
