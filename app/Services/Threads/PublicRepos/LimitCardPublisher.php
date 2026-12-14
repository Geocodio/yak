<?php

namespace App\Services\Threads\PublicRepos;

use App\Models\Thread;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\DB;

/**
 * Stores what the agent of a limited thread asks the person for, as a `public_limit` event of that thread only. The
 * text comes from an agent that may have read hostile text, so it is kept as plain text of limited length, is never
 * rendered as HTML and never starts a turn or tells anybody. The same request twice in a row is one card; once a
 * person has written in the thread, the same request again is a new card, because the person has to answer it again.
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
            $stored = DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'public_limit')->get(['payload', 'created_at']);
            $personWroteAt = DB::table('thread_turn_messages')
                ->join('task_runs', 'task_runs.id', '=', 'thread_turn_messages.task_run_id')
                ->where('task_runs.thread_id', $thread->id)
                ->whereNotNull('thread_turn_messages.author_user_id')
                ->max('thread_turn_messages.created_at');
            $unanswered = $stored
                ->filter(fn (object $event): bool => $personWroteAt === null || (string) $event->created_at > (string) $personWroteAt)
                ->map(fn (object $event): mixed => json_decode($event->payload, true));

            if ($unanswered->contains($card)) {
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

    private static function plain(string $text, int $limit): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text)), 0, $limit);
    }
}
