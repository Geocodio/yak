<?php

namespace App\Services\Threads;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Enums\ThreadAgentStatus;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\CoOwnerRequest;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Stacks\StackListing;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Walkthroughs\WalkthroughTurn;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * One status for the whole request of a thread. The first match wins:
 * closed, waiting for a co-owner, needs you, stopped, working, done. A
 * newer turn, also one that waits for its start, wins over an earlier stop. A
 * request that failed after the work was done is a stop too; a recording that failed is not.
 * `for()` and `scope()` give the same answer.
 */
final class ThreadRequestStatus
{
    private const array KEYS = ['closed', 'waiting_for_co_owner', 'needs_you', 'stopped', 'working', 'done'];

    private const array STOPPED_TASK_STATUSES = [TaskStatus::Failed, TaskStatus::Expired, TaskStatus::Cancelled];

    /** Only a turn moves such a task on, so without one it stands still. */
    public const array TURN_TASK_STATUSES = [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying];

    private const array WORKING_TASK_STATUSES = [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying, TaskStatus::AwaitingCi];

    /**
     * @return array{key: string, label: string, tone: string}
     */
    public static function for(Thread $thread): array
    {
        $key = match (true) {
            ! $thread->isOpen() => 'closed',
            CoOwnerRequest::query()->where('status', CoOwnerRequestStatus::Pending)->whereIn('task_id', $thread->tasks()->select('tasks.id'))->exists() => 'waiting_for_co_owner',
            default => self::keyForOpenThread($thread),
        };

        return self::describe($key);
    }

    /**
     * The status keys of many threads, with one query for each key instead of a few for each thread.
     *
     * @param  list<int>  $threadIds
     * @return array<int, string>
     */
    public static function keysOf(array $threadIds): array
    {
        $keys = array_fill_keys($threadIds, 'done');

        foreach ($threadIds === [] ? [] : array_reverse(array_diff(self::KEYS, ['done'])) as $key) {
            foreach (self::scope(Thread::query()->withoutVisibilityScope()->whereIn('threads.id', $threadIds), [$key])->pluck('threads.id') as $id) {
                $keys[(int) $id] = $key;
            }
        }

        return $keys;
    }

    /**
     * Narrows the threads to those whose status is one of the keys. Unknown
     * keys are ignored; with no known key the query is left alone.
     *
     * @param  Builder<Thread>  $threads
     * @param  list<string>  $keys
     * @return Builder<Thread>
     */
    public static function scope(Builder $threads, array $keys): Builder
    {
        $keys = array_values(array_intersect($keys, self::KEYS));

        if ($keys === []) {
            return $threads;
        }

        $predicates = self::predicates();

        return $threads->where(function (Builder $matching) use ($keys, $predicates): void {
            foreach (self::KEYS as $index => $key) {
                if (! in_array($key, $keys, true)) {
                    continue;
                }

                $matching->orWhere(function (Builder $group) use ($key, $index, $predicates): void {
                    foreach (array_slice(self::KEYS, 0, $index) as $earlier) {
                        $group->whereNot(fn (Builder $negated) => $predicates[$earlier]($negated));
                    }

                    if ($key !== 'done') {
                        $group->where(fn (Builder $own) => $predicates[$key]($own));
                    }
                });
            }
        });
    }

    /**
     * Sorts the threads by status, in the order of a person's attention: what needs somebody first, closed last.
     *
     * shortcut: works out the status of every visible thread, as the status filter does; keep the status in a column once a log has thousands of open threads.
     *
     * @param  Builder<Thread>  $threads
     * @return Builder<Thread>
     */
    public static function orderByStatus(Builder $threads): Builder
    {
        $places = array_flip(['needs_you', 'waiting_for_co_owner', 'working', 'stopped', 'done', 'closed']);
        $cases = '';
        $bindings = [];

        // The first case that holds wins, as the first key does in `for()`.
        foreach (self::predicates() as $key => $predicate) {
            $matching = Thread::query()->withoutGlobalScopes();
            $predicate($matching);
            $conditions = Str::after($matching->getGrammar()->compileWheres($matching->toBase()), 'where ');
            $cases .= " when {$conditions} then {$places[$key]}";
            array_push($bindings, ...$matching->getBindings());
        }

        /** @var literal-string $order Only the query grammar wrote it, and every value is bound. */
        $order = "case{$cases} else {$places['done']} end";

        return $threads->orderByRaw($order, $bindings);
    }

    /**
     * Whether the latest task failed. For a sub-thread, checks that pass after the failure answer it, as they do for its
     * main thread in {@see StackListing::states()}: somebody pushed what was missing.
     */
    public static function isFailedTask(Thread $thread, ?YakTask $head): bool
    {
        return $head?->status === TaskStatus::Failed
            && ! ($thread->isChild() && $thread->repositories->contains(fn (ThreadRepository $row): bool => $row->passedChecksSince($head->completed_at)));
    }

    /**
     * Whether the last request failed, as the thread list says it. Work that was cancelled, or that a guard holds, only stopped.
     */
    public static function hasFailed(Thread $thread): bool
    {
        $head = ThreadTasks::head($thread);

        return ThreadTurns::activeTurn($thread) === null
            && (self::isFailedTask($thread, $head) || self::hasLaterRequestFailed($head?->status, TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first()));
    }

    /**
     * Whether a request failed after the work was done. The task keeps its success then, and only its last run tells.
     */
    public static function hasLaterRequestFailed(?TaskStatus $headStatus, ?TaskRun $latestRun): bool
    {
        if ($headStatus !== TaskStatus::Success || $latestRun === null) {
            return false;
        }

        return WalkthroughTurn::hasFailedChecks($latestRun)
            || ($latestRun->endedInError() && ! app(WalkthroughTurn::class)->isRecording($latestRun) && ! ReviewLoop::isFixTurn($latestRun));
    }

    /**
     * The run of the request that failed after the work was done, or null when the last request did not fail that way.
     */
    public static function failedLaterRun(Thread $thread, ?YakTask $head): ?TaskRun
    {
        $latestRun = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

        return self::hasLaterRequestFailed($head?->status, $latestRun) && ThreadTurns::activeTurn($thread) === null ? $latestRun : null;
    }

    private static function keyForOpenThread(Thread $thread): string
    {
        $head = ThreadTasks::head($thread);
        $latestRun = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
        $hasStopped = ($head?->status === TaskStatus::Failed ? self::isFailedTask($thread, $head) : in_array($head?->status, self::STOPPED_TASK_STATUSES, true))
            || $latestRun?->turn_state === TurnState::StoppedByGuard
            || ($latestRun?->wasStoppedByPerson() === true && in_array($head?->status, self::TURN_TASK_STATUSES, true))
            || self::hasLaterRequestFailed($head?->status, $latestRun);

        return match (true) {
            $head?->status === TaskStatus::AwaitingClarification, ! $thread->hasRepository() => 'needs_you',
            $hasStopped && ThreadTurns::activeTurn($thread) === null => 'stopped',
            in_array($head?->status, self::WORKING_TASK_STATUSES, true), ThreadTurns::activeTurn($thread) !== null, ThreadAgent::hasRunning($thread->id) => 'working',
            default => 'done',
        };
    }

    /**
     * Each key's own condition on the threads query.
     *
     * @return array<string, Closure(Builder<Thread>): mixed>
     */
    private static function predicates(): array
    {
        $headStatusIn = fn (array $statuses) => fn (Builder $threads) => $threads->whereExists(fn ($head) => $head->from('tasks as head')->selectRaw('1')
            ->whereColumn('head.thread_id', 'threads.id')
            ->whereIn('head.status', array_map(fn (TaskStatus $status): string => $status->value, $statuses))
            ->whereNotExists(fn ($later) => $later->from('tasks as later')->selectRaw('1')->whereColumn('later.thread_id', 'head.thread_id')->whereColumn('later.id', '>', 'head.id')));
        $hasTurnIn = fn (array $states, bool $latestOnly) => fn (Builder $threads) => $threads->whereExists(function ($run) use ($states, $latestOnly): void {
            $run->from('task_runs as run')->selectRaw('1')
                ->whereColumn('run.thread_id', 'threads.id')
                ->whereIn('run.turn_state', array_map(fn (TurnState $state): string => $state->value, $states));

            if ($latestOnly) {
                $run->whereNotExists(fn ($later) => $later->from('task_runs as later')->selectRaw('1')->whereColumn('later.thread_id', 'run.thread_id')->whereColumn('later.id', '>', 'run.id'));
            }
        });

        // The SQL of TaskRun::wasStoppedByPerson(), for the latest turn.
        $isStoppedByPerson = fn (Builder $threads) => $threads->whereExists(fn ($run) => $run->from('task_runs as run')->selectRaw('1')
            ->whereColumn('run.thread_id', 'threads.id')
            ->where('run.turn_state', TurnState::Interrupted->value)
            ->whereNotNull('run.stopped_by_user_id')
            ->whereNotExists(fn ($later) => $later->from('task_runs as later')->selectRaw('1')->whereColumn('later.thread_id', 'run.thread_id')->whereColumn('later.id', '>', 'run.id')));

        // The SQL of TaskRun::endedInError(), for the latest turn.
        $hasEndedInError = fn (Builder $threads) => $threads->whereExists(fn ($run) => $run->from('task_runs as run')->selectRaw('1')
            ->whereColumn('run.thread_id', 'threads.id')
            ->where(fn ($ended) => $ended->where('run.turn_state', TurnState::Failed->value)
                ->orWhere(fn ($completed) => $completed->where('run.turn_state', TurnState::Completed->value)->where('run.last_result_event->is_error', true))
                ->orWhere('run.last_result_event->walkthrough_checks_failed', true))
            ->whereNotExists(fn ($later) => $later->from('task_runs as later')->selectRaw('1')->whereColumn('later.thread_id', 'run.thread_id')->whereColumn('later.id', '>', 'run.id')));

        // The SQL of what isFailedTask() leaves out.
        $isAnsweredByChecks = fn (Builder $threads) => $threads->whereNotNull('threads.parent_thread_id')->whereExists(fn ($checked) => $checked->from('thread_repositories as checked')->selectRaw('1')
            ->join('tasks as failed', 'failed.thread_id', '=', 'checked.thread_id')
            ->whereColumn('checked.thread_id', 'threads.id')
            ->where('failed.status', TaskStatus::Failed->value)
            ->where('checked.ci_status', 'passing')
            ->whereColumn('checked.ci_finished_at', '>', 'failed.completed_at')
            ->whereNotExists(fn ($later) => $later->from('tasks as later')->selectRaw('1')->whereColumn('later.thread_id', 'failed.thread_id')->whereColumn('later.id', '>', 'failed.id')));

        $isRecordingLast = fn (Builder $threads) => $threads->whereExists(fn ($run) => $run->from('task_runs as run')->selectRaw('1')
            ->join('thread_turn_messages as message', 'message.task_run_id', '=', 'run.id')
            ->whereColumn('run.thread_id', 'threads.id')
            ->where('message.kind', TurnMessageKind::Prompt->value)
            ->where('message.source', WalkthroughTurn::SOURCE)
            ->whereIn('message.intent', [WalkthroughTurn::INTENT, ReviewAddressFlow::INTENT_ADDRESS])
            ->whereNull('run.last_result_event->walkthrough_checks_failed')
            ->whereNotExists(fn ($later) => $later->from('task_runs as later')->selectRaw('1')->whereColumn('later.thread_id', 'run.thread_id')->whereColumn('later.id', '>', 'run.id')));

        return [
            'closed' => fn (Builder $threads) => $threads->where('threads.status', ThreadStatus::Closed->value),
            'waiting_for_co_owner' => fn (Builder $threads) => $threads->whereExists(fn ($request) => $request->from('co_owner_requests')->selectRaw('1')
                ->where('co_owner_requests.status', CoOwnerRequestStatus::Pending->value)
                ->whereIn('co_owner_requests.task_id', fn ($tasks) => $tasks->from('tasks')->select('tasks.id')->whereColumn('tasks.thread_id', 'threads.id'))),
            'needs_you' => fn (Builder $threads) => $threads->where(fn (Builder $any) => $any
                ->where('threads.repo', Thread::UNKNOWN_REPOSITORY)
                ->orWhere($headStatusIn([TaskStatus::AwaitingClarification]))),
            'stopped' => fn (Builder $threads) => $threads
                ->whereNot($hasTurnIn(ThreadTurns::ACTIVE_STATES, false))
                ->where(fn (Builder $any) => $any->where(fn (Builder $ended) => $ended->where($headStatusIn(self::STOPPED_TASK_STATUSES))->whereNot($isAnsweredByChecks))->orWhere($hasTurnIn([TurnState::StoppedByGuard], true))
                    ->orWhere(fn (Builder $stopped) => $stopped->where($headStatusIn(self::TURN_TASK_STATUSES))->where($isStoppedByPerson))
                    ->orWhere(fn (Builder $later) => $later->where($headStatusIn([TaskStatus::Success]))->where($hasEndedInError)->whereNot($isRecordingLast))),
            'working' => fn (Builder $threads) => $threads->where(fn (Builder $any) => $any
                ->where($headStatusIn(self::WORKING_TASK_STATUSES))
                ->orWhere($hasTurnIn(ThreadTurns::ACTIVE_STATES, false))
                // Agents run on after Claude's reply, so the thread keeps working.
                ->when(ThreadAgent::isEnabled(), fn (Builder $query) => $query->orWhereExists(fn ($agent) => $agent->from('thread_agents')->selectRaw('1')
                    ->whereColumn('thread_agents.thread_id', 'threads.id')
                    ->where('thread_agents.status', ThreadAgentStatus::Running->value)))),
        ];
    }

    /**
     * @return array{key: string, label: string, tone: string}
     */
    public static function describe(string $key): array
    {
        return match ($key) {
            'closed' => ['key' => 'closed', 'label' => 'Closed', 'tone' => 'neutral'],
            'waiting_for_co_owner' => ['key' => 'waiting_for_co_owner', 'label' => 'Waiting for a co-owner', 'tone' => 'warn'],
            'needs_you' => ['key' => 'needs_you', 'label' => 'Needs you', 'tone' => 'warn'],
            'stopped' => ['key' => 'stopped', 'label' => 'Stopped', 'tone' => 'bad'],
            'working' => ['key' => 'working', 'label' => 'Working', 'tone' => 'info'],
            default => ['key' => 'done', 'label' => 'Done', 'tone' => 'ok'],
        };
    }
}
