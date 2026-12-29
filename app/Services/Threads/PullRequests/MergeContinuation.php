<?php

namespace App\Services\Threads\PullRequests;

use App\Enums\TurnMessageKind;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Stacks\StackText;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Support\Facades\Cache;

/**
 * Goes on with the work that the agent said is left, once the last pull request of the family is merged. Asked at each
 * merge, and at the end of each turn for a merge that came while the turn ran.
 */
class MergeContinuation
{
    public function __construct(
        private readonly ThreadFamilyWork $familyWork,
        private readonly ConnectionReadyTurn $turn,
        private readonly ActiveRequester $requesters,
        private readonly ThreadAccess $access,
        private readonly ThreadActions $actions,
    ) {}

    /**
     * Two merges can end at the same moment, so the check and the start hold a lock.
     */
    public function start(Thread $thread): void
    {
        $root = $thread->rootThread();

        if (blank($root->remaining_work)) {
            return;
        }

        Cache::lock("merge-continuation:{$root->id}", 30)->block(10, fn () => $this->startLocked($root->refresh()));
    }

    private function startLocked(Thread $root): void
    {
        $merged = $this->familyWork->lastMerged($root);

        if (! $root->isOpen()
            || blank($root->remaining_work)
            || $merged === null
            || $merged->merge_keeps_open === false
            || $this->alreadyWentOn($root, $merged)
            || $this->familyWork->reasonToStayOpen($root) !== null) {
            return;
        }

        // The text of the turn is Yak's own and stays out of the conversation, so this line says why the turn starts.
        $this->actions->recordByYak($root, 'merge.continued', $root->remaining_work);
        $this->turn->continueFor($root, $this->personOf($merged, $root), StackText::afterMerge((string) $root->remaining_work), "after-merge-{$merged->id}-{$merged->pull_request_number}");
    }

    /**
     * Whether a turn already went on after the merge, for this merge or for a message that came later. The turn of a message
     * that waited before the merge does not count: whoever wrote it did not know of the merge.
     */
    private function alreadyWentOn(Thread $root, ThreadRepository $merged): bool
    {
        return TaskRun::query()
            ->where('thread_id', $root->id)
            ->where('created_at', '>=', $merged->pull_request_closed_at)
            ->whereNotExists(ThreadTurnMessage::query()->whereColumn('task_run_id', 'task_runs.id')->where('kind', TurnMessageKind::Steer)->where('thread_turn_messages.created_at', '<', $merged->pull_request_closed_at))
            ->exists();
    }

    /**
     * The person who merged, when they chose in Yak to go on or asked for the last turn themselves. Any other merge, such
     * as one of a teammate on GitHub, never lends their accounts to work that somebody else asked for.
     */
    private function personOf(ThreadRepository $merged, Thread $root): ?User
    {
        $person = $merged->merged_by_user_id === null ? null : User::query()->find($merged->merged_by_user_id);

        if ($person === null || ! $this->access->canDrive($person, $root)) {
            return null;
        }

        return $merged->merge_keeps_open === true || $this->requesters->ofLastTurn($root)?->id === $person->id ? $person : null;
    }
}
