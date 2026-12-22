<?php

namespace App\Services\CoOwner;

use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Models\AutomationRun;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Whether a text that an outsider can shape set the work of a thread off: an alert, a failed check, or the run of an
 * automation that a call or an event started. It stays true for the life of the thread and of
 * the ones that continue it, because Claude and the branch keep what the text led to.
 */
class OutsideText
{
    /** Work that Yak starts by itself: no person asked, so there is nobody whose access could be too low. */
    public const array ALERT_SOURCES = ['sentry', 'flaky-test', 'ci-failure', 'preview-repair'];

    /** What a person did not write in the thread themselves, although it can carry their name. */
    private const array NOT_WRITTEN_HERE = [PendingSteeringMessage::AUTOMATION_SOURCE, PendingSteeringMessage::STACK_SOURCE, PendingSteeringMessage::AGENT_SOURCE, ...PendingSteeringMessage::YAK_SOURCES];

    public function __construct(private readonly ThreadRequesters $requesters) {}

    public function started(Thread $thread): bool
    {
        return $this->lastArrivedAt($this->requesters->familyIds($thread)) !== null;
    }

    /**
     * Whether an outside text directs the work now: no person of Yak wrote in the thread since the last one arrived. When
     * a person writes, the work follows what they may do, until the next outside text.
     */
    public function directs(Thread $thread): bool
    {
        $familyIds = $this->requesters->familyIds($thread);
        $arrivedAt = $this->lastArrivedAt($familyIds);

        if ($arrivedAt === null) {
            return false;
        }

        // Only a person who wrote here takes the work up, not one in another part of the family.
        $here = array_values(array_filter([$thread->id, $thread->root_thread_id, $thread->continued_from_thread_id]));

        if ($this->isTextWaiting($familyIds, $here)) {
            return true;
        }

        $messages = fn (): Builder => ThreadTurnMessage::query()
            ->whereIn('kind', [TurnMessageKind::Prompt, TurnMessageKind::Steer])
            ->whereHas('taskRun', fn (Builder $run) => $run->withoutGlobalScopes()->whereIn('thread_id', $here));

        // Whatever no person wrote here can carry the outside text on: a run, an alert, or a message between threads. Only
        // Yak's own notes do not, unless they are the first text of an alert, which Yak writes as its own.
        $newestOther = (int) $messages()
            ->where(fn (Builder $other) => $other
                ->where(fn (Builder $written) => $written
                    ->where(fn (Builder $nobody) => $nobody->whereNull('source')->orWhereNotIn('source', PendingSteeringMessage::YAK_SOURCES))
                    ->where(fn (Builder $nobody) => $nobody->whereNull('author_user_id')->orWhereNull('source')->orWhereIn('source', self::NOT_WRITTEN_HERE)))
                ->orWhere(fn (Builder $alert) => $alert->whereNull('author_user_id')->whereHas('taskRun', fn (Builder $run) => $run->withoutGlobalScopes()->whereIn('source', self::ALERT_SOURCES))))
            ->max('id');

        return $messages()
            ->whereNotNull('author_user_id')
            ->whereNotIn('source', self::NOT_WRITTEN_HERE)
            ->where('created_at', '>', $arrivedAt)
            ->where('id', '>', $newestOther)
            ->doesntExist();
    }

    /**
     * Whether a text that no person wrote here has yet to reach Claude. It can wait in the queue while a person writes, and
     * is read after them.
     *
     * @param  list<int>  $familyIds
     * @param  list<int>  $here
     */
    private function isTextWaiting(array $familyIds, array $here): bool
    {
        $tasksIn = fn (array $threadIds): Builder => YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', $threadIds);

        return PendingSteeringMessage::query()
            ->where(fn (Builder $waiting) => $waiting
                ->where(fn (Builder $run) => $run->where('source', PendingSteeringMessage::AUTOMATION_SOURCE)->whereIn('root_task_id', $tasksIn($familyIds)->select('id')))
                ->orWhere(fn (Builder $relayed) => $relayed->whereIn('source', [PendingSteeringMessage::STACK_SOURCE, PendingSteeringMessage::AGENT_SOURCE])->whereIn('root_task_id', $tasksIn($here)->select('id'))))
            ->exists()
            || $tasksIn($here)->whereIn('source', self::ALERT_SOURCES)->where('status', TaskStatus::Pending)->exists();
    }

    /**
     * @param  list<int>  $threadIds
     */
    private function lastArrivedAt(array $threadIds): ?string
    {
        $named = Thread::query()->withoutGlobalScopes()->whereKey($threadIds)->get(['id', 'automation_run_id', 'started_by_run_id'])
            ->flatMap(fn (Thread $member): array => [$member->automation_run_id, $member->started_by_run_id])->filter()->all();

        // A later run can take the thread over, so every run that ever worked in it counts. A run that another automation
        // caused carries what that one read.
        $run = AutomationRun::query()->toBase()
            ->where(fn (QueryBuilder $runs) => $runs->whereIn('id', $named)->orWhereIn('thread_id', $threadIds))
            ->where(fn (QueryBuilder $runs) => $runs->whereNotNull('payload')->orWhere('trigger_depth', '>', 0))
            ->max('created_at');
        $alert = YakTask::query()->withoutGlobalScopes()->toBase()->whereIn('thread_id', $threadIds)->whereIn('source', self::ALERT_SOURCES)->max('created_at');

        return max($run, $alert);
    }
}
