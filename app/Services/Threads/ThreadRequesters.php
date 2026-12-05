<?php

namespace App\Services\Threads;

use App\Enums\TurnMessageKind;
use App\Models\TaskRun;
use App\Models\Thread;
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
     * sub-thread), with no time cut-off, for the co-owner check. A run whose
     * prompt has no author but whose task came from outside Yak adds a
     * requester with the task's own user, or only a name.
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

        $messages = $this->messages($threadIds, null)->get();

        $unattributed = TaskRun::query()
            ->whereIn('thread_id', $threadIds)
            ->whereNotIn('id', ThreadTurnMessage::query()->select('task_run_id')->where('kind', TurnMessageKind::Prompt)->where(fn ($query) => $query->whereNotNull('author_user_id')->orWhereNotNull('author_name')))
            ->with('task.author')
            ->get();

        $fromOutside = $unattributed
            ->filter(fn (TaskRun $run): bool => $run->task !== null && ! in_array((string) $run->task->source, self::SYSTEM_SOURCES, true))
            ->map(function (TaskRun $run): ThreadTurnMessage {
                $task = $run->task ?? new YakTask;
                $user = $task->author;
                $message = new ThreadTurnMessage([
                    'author_user_id' => $user?->id,
                    'author_name' => $task->author_name ?: ($task->slack_user_id ?: (string) $task->source),
                    'source' => (string) $task->source,
                ]);
                $message->setRelation('author', $user);

                return $message;
            });

        return $this->distinct($messages->concat($fromOutside));
    }

    /**
     * @param  array<int, int>  $threadIds
     * @return Builder<ThreadTurnMessage>
     */
    private function messages(array $threadIds, ?CarbonInterface $after): Builder
    {
        return ThreadTurnMessage::query()
            ->whereIn('kind', [TurnMessageKind::Prompt, TurnMessageKind::Steer])
            ->where(fn ($query) => $query->whereNull('source')->orWhere('source', '!=', 'system'))
            ->where(fn ($query) => $query->whereNotNull('author_user_id')->orWhereNotNull('author_name'))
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
