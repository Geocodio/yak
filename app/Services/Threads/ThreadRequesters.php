<?php

namespace App\Services\Threads;

use App\Enums\TurnMessageKind;
use App\Models\Thread;
use App\Models\ThreadFileEdit;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The people whose requests shaped a thread: the distinct authors of its
 * prompt and steer messages. Messages with no author are system turns.
 */
class ThreadRequesters
{
    /** Task sources where a Yak user is the person who asked. */
    private const SYSTEM_SOURCES = ['dashboard', 'app', 'manual', 'teleport', 'stack', 'system'];

    /**
     * Two messages are from one person when they share a user id, or, with no
     * user id on either, the same stored name and source. Rows from the system
     * and rows with no author are skipped. A late steer counts by its own time.
     *
     * @return Collection<int, array{user: ?User, name: string}>
     */
    public function since(Thread $thread, ?CarbonInterface $after = null): Collection
    {
        $messages = $this->messages([$thread->id], $after)->get();

        return $this->distinct($messages);
    }

    /**
     * Everyone who asked anywhere in the thread's family (its root and every
     * sub-thread), with no time cut-off, for the co-owner check. Every task in the
     * family from outside Yak with no user adds a name-only requester, whatever
     * its prompt row says, and so does everyone who saved a file.
     *
     * @return Collection<int, array{user: ?User, name: string}>
     */
    public function everyoneWhoAskedIn(Thread $thread): Collection
    {
        $rootId = $thread->root_thread_id ?? $thread->id;
        $threadIds = Thread::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->whereKey($rootId)->orWhere('root_thread_id', $rootId))
            ->pluck('id')
            ->push($thread->id)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $messages = $this->messages($threadIds, null, isForGate: true)->get();

        $tasks = YakTask::query()
            ->whereIn('thread_id', $threadIds)
            ->whereNotIn('source', self::SYSTEM_SOURCES)
            ->whereNull('author_user_id')
            ->where(fn ($query) => $query->whereNotNull('author_name')->orWhereNotNull('slack_follow_up_user_id')->orWhereNotNull('slack_user_id'))
            ->get();

        $fromOutside = $tasks->map(fn (YakTask $task): ThreadTurnMessage => new ThreadTurnMessage([
            'author_name' => $task->author_name ?: ($task->slack_follow_up_user_id ?: $task->slack_user_id),
            'source' => (string) $task->source,
        ]));

        $editorIds = ThreadFileEdit::query()->whereIn('thread_id', $threadIds)->distinct()->pluck('user_id');
        $editors = User::query()->whereIn('id', $editorIds->filter())->get()->keyBy('id');
        $fromEdits = $editorIds->map(function (mixed $userId) use ($editors): ThreadTurnMessage {
            $user = $userId === null ? null : $editors->get($userId);
            $message = new ThreadTurnMessage(['author_user_id' => $user?->id, 'author_name' => $user === null ? 'Deleted user' : null, 'source' => 'file_edit']);
            $message->setRelation('author', $user);

            return $message;
        });

        return $this->distinct($messages->concat($fromOutside)->concat($fromEdits));
    }

    /**
     * @param  array<int, int>  $threadIds
     * @return Builder<ThreadTurnMessage>
     */
    private function messages(array $threadIds, ?CarbonInterface $after, bool $isForGate = false): Builder
    {
        return ThreadTurnMessage::query()
            ->whereIn('kind', [TurnMessageKind::Prompt, TurnMessageKind::Steer])
            ->where(fn ($query) => $query->whereNull('source')->orWhere('source', '!=', 'system'))
            ->when($isForGate, fn ($query) => $query->where(fn ($inner) => $inner->whereNotNull('author_user_id')->orWhereNotNull('author_name')->orWhereNotNull('source')),
                fn ($query) => $query->where(fn ($inner) => $inner->whereNotNull('author_user_id')->orWhereNotNull('author_name')))
            ->whereHas('taskRun', fn ($query) => $query->whereIn('thread_id', $threadIds))
            ->when($after !== null, fn ($query) => $query->where('created_at', '>', $after))
            ->with('author')
            ->orderBy('id');
    }

    /**
     * @param  Collection<int, ThreadTurnMessage>  $messages
     * @return Collection<int, array{user: ?User, name: string}>
     */
    private function distinct(Collection $messages): Collection
    {
        return $messages
            ->unique(fn (ThreadTurnMessage $message): string => $message->author_user_id !== null
                ? 'user:' . $message->author_user_id
                : 'name:' . $message->source . ':' . $message->author_name)
            ->map(fn (ThreadTurnMessage $message): array => [
                'user' => $message->author,
                'name' => (string) ($message->author_name ?? $message->author?->name ?: $message->source),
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
