<?php

namespace App\Services\Threads;

use App\Enums\TurnMessageKind;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The people whose requests shaped a thread: the distinct authors of its
 * prompt and steer messages. Messages with no author are system turns.
 */
class ThreadRequesters
{
    /**
     * Two messages are from one person when they share a user id, or, with no
     * user id on either, the same stored name and source.
     *
     * @return Collection<int, array{user: ?User, name: string}>
     */
    public function since(Thread $thread, ?CarbonInterface $after = null): Collection
    {
        $messages = ThreadTurnMessage::query()
            ->whereIn('kind', [TurnMessageKind::Prompt, TurnMessageKind::Steer])
            ->where(fn ($query) => $query->whereNotNull('author_user_id')->orWhereNotNull('author_name'))
            ->whereHas('taskRun', function ($query) use ($thread, $after): void {
                $query->where('thread_id', $thread->id);

                if ($after !== null) {
                    $query->where('started_at', '>', $after);
                }
            })
            ->with('author')
            ->orderBy('id')
            ->get();

        return $messages
            ->unique(fn (ThreadTurnMessage $message): string => $message->author_user_id !== null
                ? 'user:' . $message->author_user_id
                : 'name:' . $message->source . ':' . $message->author_name)
            ->map(fn (ThreadTurnMessage $message): array => [
                'user' => $message->author,
                'name' => (string) ($message->author_name ?? $message->author?->name),
            ])
            ->values();
    }

    /**
     * @return Collection<int, array{user: ?User, name: string}>
     */
    public function sinceLastPullRequest(Thread $thread): Collection
    {
        $openedAt = $thread->tasks()->max('pr_opened_at');

        return $this->since($thread, $openedAt === null ? null : Carbon::parse($openedAt));
    }
}
