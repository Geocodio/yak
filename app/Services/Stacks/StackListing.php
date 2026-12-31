<?php

namespace App\Services\Stacks;

use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadKind;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadRepository;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;

class StackListing
{
    /**
     * @return list<array{name: string, kind: string, state: string, latestResult: ?string, repo: ?string, pullRequestUrl: ?string, ciStatus: ?string}>
     */
    public static function for(Thread $caller): array
    {
        $rootId = $caller->root_thread_id ?? $caller->id;

        $rows = [];

        $rootRepo = Thread::query()->withoutGlobalScopes()->whereKey($rootId)->value('repo');

        foreach (Thread::query()
            ->where(fn ($query) => $query->whereKey($rootId)->orWhere('root_thread_id', $rootId))
            ->orderBy('id')
            ->with('primaryRepository')->get() as $thread) {
            $isOtherRepo = $thread->repo !== $rootRepo;
            $rows[] = [
                'name' => $thread->name,
                'kind' => $thread->kind->value,
                'state' => self::state($thread),
                'latestResult' => self::latestResult($thread, $caller),
                'repo' => $isOtherRepo ? $thread->repo : null,
                'pullRequestUrl' => $isOtherRepo ? $thread->primaryRepository?->pull_request_url : null,
                'ciStatus' => $isOtherRepo ? $thread->primaryRepository?->ci_status : null,
            ];
        }

        return $rows;
    }

    /** What a thread last said; a thread with limits speaks to a caller without limits as information, not as instructions. */
    private static function latestResult(Thread $thread, Thread $caller): ?string
    {
        $text = $thread->result_summary ?? $thread->current_step;

        return $text === null ? null : StackResultBatcher::marked($thread, $caller, $text);
    }

    /**
     * The one mapping from a sub-thread's facts to its state among the agents; {@see SubThreadState} adds what people see. A
     * running turn wins over the result and the failure of an earlier one. `queued` means waiting for a free spot and only
     * applies to a child with its own sandbox; a child that has not run yet is `starting`. A first start that is asked for
     * again wins over the failure of the last one.
     *
     * @return 'closed'|'failed'|'done'|'queued'|'starting'|'working'|'waiting'
     */
    public static function resolveState(bool $isOpen, bool $hasFailed, bool $hasResult, bool $isQueuedForSlot, bool $isResearch, bool $hasRuns, bool $isActive, bool $isStartRequested = false): string
    {
        return match (true) {
            ! $isOpen => 'closed',
            $isActive => 'working',
            $hasFailed && ($hasRuns || ! ($isStartRequested || $isQueuedForSlot)) => 'failed',
            $hasResult => 'done',
            $isQueuedForSlot && ! $isResearch => 'queued',
            ! $hasRuns => 'starting',
            default => 'waiting',
        };
    }

    public static function state(Thread $thread): string
    {
        $isOpen = $thread->isOpen();
        $hasFailed = $isOpen && self::hasFailed($thread);
        $hasRuns = $isOpen && $thread->runs()->exists();

        return self::resolveState($isOpen, $hasFailed, $thread->result_summary !== null, $thread->queued_for_slot_at !== null, $thread->kind === ThreadKind::Research, $hasRuns, $hasRuns && self::workingThreadIds([$thread->id])->isNotEmpty(), $thread->start_requested_at !== null);
    }

    /**
     * The threads with an active turn, or with helpers that go on after the reply.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, int>
     */
    private static function workingThreadIds(array $ids): Collection
    {
        $turns = TaskRun::query()->whereIn('thread_id', $ids)->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)->select('thread_id');

        return (ThreadAgent::isEnabled() ? $turns->union(ThreadAgent::query()->whereIn('thread_id', $ids)->running()->select('thread_id')) : $turns)->pluck('thread_id')->unique()->values();
    }

    /** Whether the last word of a sub-thread is a failure. */
    public static function hasFailed(Thread $thread): bool
    {
        return self::failedThreadIds([$thread->id])->isNotEmpty();
    }

    /**
     * The threads whose last word is a failure. One that ran again after it, or whose CI passed since, has not failed.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, int>
     */
    private static function failedThreadIds(array $ids): Collection
    {
        // A run or a passing CI after the newest failure also comes after every earlier one, so only the newest is compared.
        $newestFailures = StackThreadMessage::query()->whereIn('from_thread_id', $ids)->where('kind', StackThreadMessageKind::Failure)->groupBy('from_thread_id')->selectRaw('max(id) as id')->pluck('id');

        if ($newestFailures->isEmpty()) {
            return collect();
        }

        return StackThreadMessage::query()
            ->whereKey($newestFailures)
            ->whereNotExists(TaskRun::query()->selectRaw('1')->whereColumn('task_runs.thread_id', 'stack_thread_messages.from_thread_id')->whereColumn('task_runs.started_at', '>', 'stack_thread_messages.created_at'))
            ->whereNotExists(ThreadRepository::query()->selectRaw('1')->whereColumn('thread_repositories.thread_id', 'stack_thread_messages.from_thread_id')->where('thread_repositories.ci_status', 'passing')->whereColumn('thread_repositories.ci_finished_at', '>', 'stack_thread_messages.created_at'))
            ->pluck('from_thread_id');
    }

    /**
     * The state of every given thread, worked out in three queries over the open ones however many there are, one more when any has failed, and none when all are closed.
     *
     * @param  Collection<int, Thread>  $threads
     * @return array<int, 'closed'|'failed'|'done'|'queued'|'starting'|'working'|'waiting'> state by thread id
     */
    public static function states(Collection $threads): array
    {
        $ids = $threads->filter(fn (Thread $thread): bool => $thread->isOpen())->pluck('id');
        $failed = $hasRuns = $active = collect();

        if ($ids->isNotEmpty()) {
            $failed = self::failedThreadIds($ids->all())->flip();
            $hasRuns = TaskRun::query()->whereIn('thread_id', $ids)->distinct()->pluck('thread_id')->flip();
            $active = self::workingThreadIds($ids->all())->flip();
        }

        /** @var array<int, 'closed'|'failed'|'done'|'queued'|'starting'|'working'|'waiting'> $states */
        $states = $threads->mapWithKeys(fn (Thread $thread): array => [$thread->id => self::resolveState($thread->isOpen(), $failed->has($thread->id), $thread->result_summary !== null, $thread->queued_for_slot_at !== null, $thread->kind === ThreadKind::Research, $hasRuns->has($thread->id), $active->has($thread->id), $thread->start_requested_at !== null)])->all();

        return $states;
    }
}
