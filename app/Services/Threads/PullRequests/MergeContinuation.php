<?php

namespace App\Services\Threads\PullRequests;

use App\DataTransferObjects\TurnSpeaker;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Stacks\StackText;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Database\Eloquent\Builder;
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
            || $merged->merge_waits_for_message
            // A choice without a person is from a release whose button said that Yak waits for a message.
            || ($merged->merge_keeps_open === true && $merged->merged_by_user_id === null)
            // Closing the last one without a merge can mean that its work is not wanted, so a person decides.
            || $this->familyWork->closedOneAfter($merged, $root)
            || $this->alreadyWentOn($root, $merged)
            || $this->familyWork->reasonToStayOpen($root) !== null) {
            return;
        }

        $work = (string) $root->remaining_work;

        // The text of the turn is Yak's own and stays out of the conversation, so a line says why the turn starts.
        $this->turn->continueFor($root, $this->personOf($merged, $root), StackText::afterMerge($work), $this->sendKeyOf($merged), fn () => $this->actions->recordByYak($root, 'merge.continued', $work));
    }

    /**
     * Whether Yak already went on after this merge, or somebody wrote in the thread after it: what they say comes first. An
     * answer to a question of Claude lets the turn go on, so it does not count; a cancelled question tells Claude to stop, so
     * it does. A message that waited before the merge does not count: it keeps its own time, and the prompt row of its turn
     * is empty.
     */
    private function alreadyWentOn(Thread $root, ThreadRepository $merged): bool
    {
        return ThreadTurnMessage::query()
            ->whereIn('task_run_id', TaskRun::query()->select('id')->where('thread_id', $root->id))
            ->where(fn (Builder $message) => $message
                ->where('send_key', $this->sendKeyOf($merged))
                ->orWhere(fn (Builder $written) => $written
                    ->where('created_at', '>=', $merged->pull_request_closed_at)
                    ->whereNotNull('source')
                    ->where(fn (Builder $answer) => $answer->whereNull('answered_questions')->orWhere('answered_questions->cancelled', true))
                    ->whereNotIn('source', [...PendingSteeringMessage::YAK_SOURCES, ...PendingSteeringMessage::NAMED_SOURCES, TurnSpeaker::SENTRY_SOURCE])
                    ->where(fn (Builder $text) => $text->whereNull('text')->orWhere('text', '!=', ''))))
            ->exists();
    }

    private function sendKeyOf(ThreadRepository $merged): string
    {
        return ConnectionReadyTurn::AFTER_MERGE_SEND_KEY . "{$merged->id}-{$merged->pull_request_number}";
    }

    /**
     * The person who merged, or whose waiting merge chose to go on, when all work in the thread is theirs. A
     * choice in the menu never lends their accounts: somebody else can have asked for the work, also after they chose.
     */
    private function personOf(ThreadRepository $merged, Thread $root): ?User
    {
        $person = $merged->merged_by_user_id === null ? null : User::query()->find($merged->merged_by_user_id);

        return $person !== null && $this->turn->mayContinueAs($person, $root) ? $person : null;
    }
}
