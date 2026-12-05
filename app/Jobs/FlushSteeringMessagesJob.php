<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FlushSteeringMessagesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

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

    /**
     * The Yak user who wrote every folded message, so the follow-up speaks for them as a reply on an idle thread
     * does. Null when the messages have two or more authors, an author without a Yak account, or any text Yak wrote
     * itself (a CI result or a system note): the follow-up then speaks for nobody.
     *
     * @param  Collection<int, PendingSteeringMessage>  $messages
     */
    private static function soleLinkedSender(Collection $messages): ?User
    {
        $authorIds = $messages->pluck('author_user_id')->unique();

        if ($messages->contains(fn (PendingSteeringMessage $message): bool => $message->isFromYak()) || $authorIds->count() !== 1 || $authorIds->first() === null) {
            return null;
        }

        return User::query()->whereKey((int) $authorIds->first())->first();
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

        $instructions = "While you were working, these replies arrived:\n\n"
            . PendingSteeringMessage::render($messages);

        $reviewerLogins = $messages->pluck('reviewer_login')->filter()->unique()->values()->all();

        // The follow-up, the record of who sent each folded message, its mark and the deletion of the queued rows
        // commit together: a message is never removed without its record, and a failed record leaves no follow-up.
        $child = DB::transaction(function () use ($factory, $root, $instructions, $reviewerLogins, $messages): ?YakTask {
            $child = $factory->create($root, $instructions, 'steering', null, $reviewerLogins, attachments: $messages->flatMap->attachments->values(), replier: self::soleLinkedSender($messages));

            if ($child !== null) {
                PendingSteeringMessage::recordDrained($messages, isFoldedWithoutRun: true);
                $child->forceFill(['senders_recorded_at' => now()])->save();
                PendingSteeringMessage::whereIn('id', $messages->pluck('id'))->delete();
            }

            return $child;
        });

        if ($child !== null) {
            PendingSteeringMessage::publishChange($this->rootTaskId);
        }
    }
}
