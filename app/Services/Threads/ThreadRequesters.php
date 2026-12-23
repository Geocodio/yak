<?php

namespace App\Services\Threads;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TurnMessageKind;
use App\Models\PendingSteeringMessage;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadFileEdit;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The people whose requests shaped a thread. `since()` names the authors of a thread's prompt and steer messages for
 * the pull request text. `everyoneWhoAskedIn()` gathers, for the co-owner check, every person who shaped the work
 * anywhere in the thread's family: message authors, task authors and starters, file editors, teleporters, the
 * senders of queued messages folded into a description, and the people who asked for a sub-thread or ran it again.
 */
class ThreadRequesters
{
    /**
     * Task sources written by Yak itself or for a signed-in Yak user (whose id is the task's starter): a task under
     * one with no author user adds nobody. A source that carries text from a person outside Yak is never on it. The run
     * of an automation asks in the name of its maker, who is the starter. When an
     * outside text set it off, the co-owner gate still holds a change of Yak's own config files.
     */
    public const array SOURCES_ADDING_NOBODY = ['dashboard', 'app', 'manual', 'teleport', 'stack', 'system', 'ci', 'cli', 'ci-failure', 'flaky-test', 'preview-repair', 'automation', PendingSteeringMessage::AGENT_SOURCE];

    /**
     * Sources `TurnSpeaker` treats as written by Yak that the gate still judges without an author: a Sentry alert
     * carries text from production errors, which outside users can shape, and a steering follow-up adds nobody only
     * once its senders are recorded.
     */
    public const array YAK_SOURCES_JUDGED_BY_THE_GATE = ['sentry', 'steering'];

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

        return $this->distinct($messages->concat($this->noteAuthors($messages))->concat($this->askedFor($thread)), fallsBackToSource: false);
    }

    /**
     * Everyone who asked anywhere in the thread's family (its root and every
     * sub-thread), with no time cut-off, for the co-owner check. Every task in the
     * family adds its author and its starter, whatever its source; a task from
     * outside Yak with no author user adds a name-only requester, whatever its
     * prompt row says; and so does everyone who saved a file, teleported a
     * thread, or wrote a queued message a retry folded into a description.
     *
     * An alert that nobody sent counts as a requester without access, because outsiders can shape its text. A caller that
     * asks which people are behind the work leaves it out with `$countsAlerts`.
     *
     * @return Collection<int, array{user: ?User, name: string}>
     */
    public function everyoneWhoAskedIn(Thread $thread, bool $countsAlerts = true): Collection
    {
        $family = $this->family($thread);
        $threadIds = self::idsOf($family, $thread);
        $askedIds = $family->flatMap(fn (object $row): array => self::withPeople(json_decode($row->asked_by_user_ids ?? '[]', true), $row->brief_by_user_id) ?? [])->unique()->values();

        $messages = $this->messages($threadIds, null, isForGate: true)->get();

        $tasks = YakTask::query()->withoutGlobalScopes()
            ->whereIn('thread_id', $threadIds)
            ->get(['id', 'source', 'author_user_id', 'author_name', 'started_by_user_id', 'slack_follow_up_user_id', 'slack_user_id', 'senders_recorded_at']);
        $editorIds = ThreadFileEdit::query()->whereIn('thread_id', $threadIds)->distinct()->pluck('user_id');
        $teleporterIds = Teleport::query()->whereIn('thread_id', $threadIds)->distinct()->pluck('user_id');
        $drained = DB::table('drained_send_keys')->whereIn('root_task_id', $tasks->pluck('id'))
            ->where(fn ($query) => $query->whereNotNull('author_user_id')->orWhere(fn ($outside) => $outside->whereNotNull('source')->whereNotIn('source', [...PendingSteeringMessage::YAK_SOURCES, PendingSteeringMessage::STACK_SOURCE])))
            ->distinct()
            ->get(['author_user_id', 'author_name', 'source']);
        $userIds = $tasks->pluck('author_user_id')->merge($tasks->pluck('started_by_user_id'))->merge($editorIds)->merge($teleporterIds)->merge($drained->pluck('author_user_id'))->merge($askedIds)->filter()->unique()->values();
        $users = User::query()->whereIn('id', $userIds)->get()->keyBy('id');

        $person = function (mixed $userId, string $source) use ($users): ThreadTurnMessage {
            $user = $userId === null ? null : $users->get($userId);
            $message = new ThreadTurnMessage(['author_user_id' => $user?->id, 'author_name' => $user === null ? 'Deleted user' : null, 'source' => $source]);
            $message->setRelation('author', $user);

            return $message;
        };

        $fromTasks = $tasks->flatMap(function (YakTask $task) use ($person, $countsAlerts): array {
            $people = [];

            if ($task->author_user_id !== null) {
                $people[] = $person($task->author_user_id, (string) $task->source);
            } elseif (! $this->addsNobodyWithoutAuthor($task) && ($countsAlerts || $task->source !== TurnSpeaker::SENTRY_SOURCE)) {
                $people[] = new ThreadTurnMessage([
                    'author_name' => $task->author_name ?: ($task->slack_follow_up_user_id ?: ($task->slack_user_id ?: (string) $task->source ?: 'unknown')),
                    'source' => (string) $task->source,
                ]);
            }

            if ($task->started_by_user_id !== null) {
                $people[] = $person($task->started_by_user_id, 'started_by');
            }

            return $people;
        });

        $fromEdits = $editorIds->map(fn (mixed $userId): ThreadTurnMessage => $person($userId, 'file_edit'));
        $fromTeleports = $teleporterIds->map(fn (mixed $userId): ThreadTurnMessage => $person($userId, 'teleport'));
        $fromAsked = $askedIds->map(fn (int $userId): ThreadTurnMessage => $person($userId, 'asked'));
        $fromQueue = $drained->map(fn (object $row): ThreadTurnMessage => $row->author_user_id !== null
            ? $person($row->author_user_id, 'queued')
            : new ThreadTurnMessage(['author_name' => $row->author_name ?: $row->source, 'source' => (string) $row->source]));

        $fromNotes = $this->noteAuthors($messages);

        return $this->distinct($messages->concat($fromTasks)->concat($fromEdits)->concat($fromTeleports)->concat($fromQueue)->concat($fromNotes)->concat($fromAsked), fallsBackToSource: true);
    }

    /**
     * The threads whose work shaped this one: its root and sub-threads, and those it continues from or that continue it.
     *
     * @return list<int>
     */
    public function familyIds(Thread $thread): array
    {
        return self::idsOf($this->family($thread), $thread);
    }

    /**
     * @param  Collection<int, object{id: int|string, brief_by_user_id: int|null, asked_by_user_ids: string|null}>  $family
     * @return list<int>
     */
    private static function idsOf(Collection $family, Thread $thread): array
    {
        return array_values($family->pluck('id')->map(fn (mixed $id): int => (int) $id)->push((int) $thread->id)->unique()->all());
    }

    /**
     * Adds people to a stored list of people who asked. Nobody leaves the list.
     *
     * @param  list<int>|null  $userIds
     * @return list<int>|null
     */
    public static function withPeople(?array $userIds, ?int ...$added): ?array
    {
        return array_values(array_unique(array_filter([...$userIds ?? [], ...$added]))) ?: null;
    }

    /**
     * The people stored on a sub-thread: who wrote the brief, who asked for it before and who ran it again. They count
     * also when the sub-thread never had a turn.
     *
     * @return Collection<int, ThreadTurnMessage>
     */
    private function askedFor(Thread $child): Collection
    {
        $userIds = self::withPeople($child->asked_by_user_ids, $child->brief_by_user_id);

        return $userIds === null ? collect() : User::query()->whereIn('id', $userIds)->get()->map(function (User $user): ThreadTurnMessage {
            $message = new ThreadTurnMessage(['author_user_id' => $user->id, 'source' => 'asked']);
            $message->setRelation('author', $user);

            return $message;
        });
    }

    /**
     * The people who wrote the notes of the note sets among the messages: a note set is sent by one person but holds
     * a teammate's notes, which shaped the work as well. The card names each author; the users are read once, and
     * only when a card names someone the messages did not already load. A message without a note set costs nothing.
     *
     * @param  Collection<int, ThreadTurnMessage>  $messages
     * @return Collection<int, ThreadTurnMessage>
     */
    private function noteAuthors(Collection $messages): Collection
    {
        $entries = $messages
            ->flatMap(fn (ThreadTurnMessage $message): array => $message->note_set['notes'] ?? [])
            ->unique(fn (array $note): string => $note['authorUserId'] !== null ? 'user:' . $note['authorUserId'] : 'name:' . $note['authorName']);

        if ($entries->isEmpty()) {
            return collect();
        }

        $known = $messages->pluck('author')->filter()->keyBy('id');
        $missingIds = $entries->pluck('authorUserId')->filter()->unique()->reject(fn (int $id): bool => $known->has($id))->values();
        $users = $known->union($missingIds->isEmpty() ? [] : User::query()->whereIn('id', $missingIds)->get()->keyBy('id'));

        return $entries->map(function (array $note) use ($users): ThreadTurnMessage {
            $user = $note['authorUserId'] === null ? null : $users->get($note['authorUserId']);
            $message = new ThreadTurnMessage(['author_user_id' => $user?->id, 'author_name' => $note['authorName'], 'source' => 'note']);
            $message->setRelation('author', $user);

            return $message;
        })->values();
    }

    /**
     * A task with no author user from a source Yak writes, or a flushed follow-up whose folded senders are recorded
     * in `drained_send_keys` (counted there), adds nobody by itself. A follow-up flushed before senders were recorded
     * carries text from people recorded nowhere, so it stays a requester without access.
     */
    private function addsNobodyWithoutAuthor(YakTask $task): bool
    {
        if ($task->source === 'steering') {
            return $task->senders_recorded_at !== null;
        }

        return in_array((string) $task->source, self::SOURCES_ADDING_NOBODY, true);
    }

    /**
     * The thread, its root and every sub-thread, every thread it continues from (`/clear`, a move to another
     * repository, a teleport onto an earlier thread) and every thread that continues from it, with their
     * sub-threads, in one recursive query. UNION drops rows already found, so a cycle ends.
     * The recursive member reads the CTE once, as MariaDB requires. Each row carries the people stored on its thread.
     *
     * @return Collection<int, object{id: int|string, brief_by_user_id: int|null, asked_by_user_ids: string|null}>
     */
    private function family(Thread $thread): Collection
    {
        return collect(DB::select(<<<'SQL'
            WITH RECURSIVE family (id, root_thread_id, continued_from_thread_id) AS (
                SELECT id, root_thread_id, continued_from_thread_id FROM threads WHERE id = ?
                UNION
                SELECT threads.id, threads.root_thread_id, threads.continued_from_thread_id
                FROM threads
                JOIN family ON threads.id = family.root_thread_id
                    OR threads.id = family.continued_from_thread_id
                    OR threads.root_thread_id = family.id
                    OR threads.continued_from_thread_id = family.id
            )
            SELECT threads.id, threads.brief_by_user_id, threads.asked_by_user_ids FROM family JOIN threads ON threads.id = family.id
            SQL, [$thread->id]));
    }

    /**
     * @param  array<int, int>  $threadIds
     * @return Builder<ThreadTurnMessage>
     */
    private function messages(array $threadIds, ?CarbonInterface $after, bool $isForGate = false): Builder
    {
        return ThreadTurnMessage::query()
            ->whereIn('kind', [TurnMessageKind::Prompt, TurnMessageKind::Steer])
            ->where(fn ($query) => $query->whereNull('source')->orWhereNotIn('source', PendingSteeringMessage::YAK_SOURCES))
            // A hand-over between threads that names nobody is Yak's own text: the people behind it are counted by what they asked. An alert is counted by its task.
            ->when($isForGate, fn ($query) => $query->where(fn ($inner) => $inner->whereNotNull('author_user_id')->orWhereNotNull('author_name')->orWhereNotIn('source', [PendingSteeringMessage::STACK_SOURCE, TurnSpeaker::SENTRY_SOURCE])),
                fn ($query) => $query->where(fn ($inner) => $inner->whereNotNull('author_user_id')->orWhereNotNull('author_name')))
            ->whereHas('taskRun', fn ($query) => $query->withoutGlobalScopes()->whereIn('thread_id', $threadIds))
            ->when($after !== null, fn ($query) => $query->where('created_at', '>', $after))
            ->with('author')
            ->orderBy('id');
    }

    /**
     * An empty stored name never becomes a name: the person's Yak name is used, and only the co-owner check, which
     * never prints names, falls back to the source.
     *
     * @param  Collection<int, ThreadTurnMessage>  $messages
     * @return Collection<int, array{user: ?User, name: string}>
     */
    private function distinct(Collection $messages, bool $fallsBackToSource): Collection
    {
        return $messages
            ->unique(fn (ThreadTurnMessage $message): string => $message->author_user_id !== null
                ? 'user:' . $message->author_user_id
                : 'name:' . $message->source . ':' . $message->author_name)
            ->map(fn (ThreadTurnMessage $message): array => [
                'user' => $message->author,
                'name' => filled($message->author_name) ? (string) $message->author_name : (string) ($message->author?->name ?: ($fallsBackToSource ? $message->source : '')),
            ])
            ->values();
    }
}
