<?php

namespace App\Services\CoOwner;

use App\Enums\TurnMessageKind;
use App\Models\AutomationRun;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether a text that an outsider can shape set the work of a thread off: an alert, a failed check, or the run of an
 * automation that a call or an event started. It stays true for the life of the thread, because Claude keeps the text.
 */
class OutsideText
{
    /** Work that Yak starts by itself: no person asked, so there is nobody whose access could be too low. */
    public const array ALERT_SOURCES = ['sentry', 'flaky-test', 'ci-failure', 'preview-repair'];

    /** What a person did not write in the thread themselves, although it can carry their name. */
    private const array NOT_WRITTEN_HERE = ['automation', PendingSteeringMessage::STACK_SOURCE, PendingSteeringMessage::AGENT_SOURCE, ...PendingSteeringMessage::YAK_SOURCES];

    public function started(Thread $thread): bool
    {
        $threadIds = self::threadIds($thread);

        if (YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', $threadIds)->whereIn('source', self::ALERT_SOURCES)->exists()) {
            return true;
        }

        $named = Thread::query()->withoutGlobalScopes()->whereKey($threadIds)->get(['id', 'automation_run_id', 'started_by_run_id'])
            ->flatMap(fn (Thread $member): array => [$member->automation_run_id, $member->started_by_run_id])->filter()->all();

        // A later run can take the thread over, so every run that ever worked in it counts. A run that another automation
        // caused carries what that one read.
        return AutomationRun::query()
            ->where(fn (Builder $runs) => $runs->whereKey($named)->orWhereIn('thread_id', $threadIds))
            ->where(fn (Builder $runs) => $runs->whereNotNull('payload')->orWhere('trigger_depth', '>', 0))
            ->exists();
    }

    /** Whether a person of Yak wrote in the thread. From then on the work follows what they may do. */
    public function wasTakenUpByPerson(Thread $thread): bool
    {
        return ThreadTurnMessage::query()
            ->whereIn('kind', [TurnMessageKind::Prompt, TurnMessageKind::Steer])
            ->whereNotNull('author_user_id')
            ->whereNotIn('source', self::NOT_WRITTEN_HERE)
            ->whereHas('taskRun', fn (Builder $run) => $run->withoutGlobalScopes()->whereIn('thread_id', self::threadIds($thread)))
            ->exists();
    }

    /**
     * @return list<int>
     */
    private static function threadIds(Thread $thread): array
    {
        return array_values(array_unique([(int) $thread->id, (int) ($thread->root_thread_id ?? $thread->id)]));
    }
}
