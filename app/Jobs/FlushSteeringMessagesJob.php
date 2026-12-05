<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushSteeringMessagesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    /** The follow-up's own text. The queued messages come before it in the turn's prompt. */
    public const string INSTRUCTIONS = 'Act on the replies that arrived while you were working. They are above this message, each under the line that names who sent it. If none are shown above, an earlier turn already had them: say so in one sentence and change nothing.';

    public function __construct(public readonly int $rootTaskId)
    {
        $this->onQueue('default');
    }

    /**
     * Flushes the chain's queued messages shortly, when there are any.
     */
    public static function dispatchIfQueued(YakTask $task): void
    {
        $root = $task->rootTask();

        if (PendingSteeringMessage::where('root_task_id', $root->id)->exists()) {
            self::dispatch($root->id)->delay(now()->addSeconds(5));
        }
    }

    /**
     * Keyed on the chain root so two Success transitions in the same chain
     * within the delay window collapse into a single flush — otherwise both
     * could read the same un-flushed message set and create duplicate
     * follow-ups (spec requires exactly ONE follow-up per batch).
     *
     * The unique lock also DROPS a second dispatch arriving while a flush is
     * pending — a message landing in that window waits for the chain's next
     * Success transition instead of flushing immediately. That's an accepted
     * tradeoff versus duplicate follow-ups.
     */
    public function uniqueId(): string
    {
        return (string) $this->rootTaskId;
    }

    public function handle(FollowUpTaskFactory $factory): void
    {
        $messages = PendingSteeringMessage::where('root_task_id', $this->rootTaskId)->with('attachments')->orderBy('id')->get();

        if ($messages->isEmpty()) {
            return;
        }

        $root = YakTask::find($this->rootTaskId);

        if ($root === null) {
            $messages->flatMap->attachments->each(fn (TaskAttachment $attachment) => $attachment->delete());
            PendingSteeringMessage::whereIn('id', $messages->pluck('id'))->delete();
            PendingSteeringMessage::publishChange($this->rootTaskId);

            return;
        }

        // A code run still working the branch gets the messages when it pushes
        // or finishes, which dispatches this job again. Answer-only runs never
        // touch the branch, so they do not hold the messages back.
        $isCodeRunActive = $root->conversation()->contains(fn (YakTask $member): bool => ! $member->answer_only
            && in_array($member->status, [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying], true));

        if ($isCodeRunActive) {
            return;
        }

        // The messages stay queued: the follow-up's turn drains them, so each reaches Claude under the line naming
        // its own sender and is stored on its own row. The follow-up itself speaks for nobody.
        $unread = PendingSteeringMessage::where('root_task_id', $this->rootTaskId)->unread()->get();

        if ($unread->isEmpty()) {
            return;
        }

        $reviewerLogins = $unread->pluck('reviewer_login')->filter()->unique()->values()->all();

        if ($factory->create($root, self::INSTRUCTIONS, 'steering', null, $reviewerLogins) !== null) {
            PendingSteeringMessage::publishChange($this->rootTaskId);
        }
    }
}
