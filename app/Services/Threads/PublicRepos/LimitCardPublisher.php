<?php

namespace App\Services\Threads\PublicRepos;

use App\Models\Thread;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\DB;

/**
 * Stores what the agent of a limited thread asks the person for, as a `public_limit` event of that thread only. The
 * text comes from an agent that may have read hostile text, so it is kept as plain text of limited length, is never
 * rendered as HTML and never starts a turn or tells anybody. The same request is one card in a turn; the next turn that asks
 * for it again gets a new card.
 */
class LimitCardPublisher
{
    public const int SOURCE_LIMIT = 300;

    public const int NEEDED_LIMIT = 1000;

    public const int CARD_LIMIT = 20;

    public function __construct(private readonly ThreadEventPublisher $events) {}

    /**
     * Returns false when the thread already holds the most cards it may hold.
     */
    public function publish(Thread $thread, string $source, string $needed): bool
    {
        $card = ['source' => self::plain($source, self::SOURCE_LIMIT), 'needed' => self::plain($needed, self::NEEDED_LIMIT)];

        $isStored = DB::transaction(function () use ($thread, $card): bool {
            DB::table('threads')->where('id', $thread->id)->lockForUpdate()->value('id');
            $stored = DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'public_limit')->get(['sequence', 'payload']);
            $turnStart = $this->currentTurnStart($thread);
            $inThisTurn = $stored
                ->filter(fn (object $event): bool => $turnStart === null || $event->sequence >= $turnStart)
                ->map(fn (object $event): mixed => json_decode($event->payload, true));

            if ($inThisTurn->contains($card)) {
                return true;
            }

            if ($stored->count() >= self::CARD_LIMIT) {
                return false;
            }

            $this->events->record($thread->id, 'public_limit', $card);

            return true;
        });

        $this->events->flush();

        return $isStored;
    }

    /**
     * The sequence of the first running event of the newest turn: a request is stored once from there on.
     */
    private function currentTurnStart(Thread $thread): ?int
    {
        $latest = DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'turn')->orderByDesc('sequence')->value('payload');

        if ($latest === null) {
            return null;
        }

        $turnId = json_decode((string) $latest, true)['turnId'] ?? null;
        $start = DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'turn')
            ->where('payload->turnId', $turnId)->where('payload->state', 'running')->min('sequence');

        return $start === null ? null : (int) $start;
    }

    private static function plain(string $text, int $limit): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text)), 0, $limit);
    }
}
