<?php

namespace App\Channels\Slack;

use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\ThreadAgents;
use App\Services\Threads\ThreadTurns;

/**
 * Ends all of Yak's work in a Slack thread when someone tells it to stop: waiting messages go first so that no turn
 * starts afterwards, then the running or waiting turn and its agents end, then each task still in progress is
 * cancelled without a notice. A finished task and its pull request stay as they are, and the thread's queue is not
 * paused, so a later mention runs. A message that takes an allowance back stays and goes along with that later turn.
 */
class ThreadStop
{
    public function __construct(
        private readonly ThreadTurns $turns,
        private readonly ThreadAgents $agents,
        private readonly TaskActions $actions,
    ) {}

    public function stop(string $channel, string $threadTs): void
    {
        $tasks = YakTask::query()->where('slack_channel', $channel)->where('slack_thread_ts', $threadTs)->get();

        $tasks->map(fn (YakTask $task): int => $task->rootTask()->id)->unique()->each(
            fn (int $rootTaskId) => PendingSteeringMessage::query()->where('root_task_id', $rootTaskId)->unread()->with('attachments')->get()
                ->each(fn (PendingSteeringMessage $message) => $message->withdraw())
        );

        Thread::query()->whereIn('id', $tasks->pluck('thread_id')->filter()->unique())->get()->each(function (Thread $thread): void {
            $this->turns->stop($thread, pausesQueue: false);
            $this->agents->stopAll($thread);
        });

        $tasks->whereIn('status', TaskActions::CANCELLABLE)->each(function (YakTask $task): void {
            try {
                $this->actions->cancel($task, null, isQuiet: true);
            } catch (ThreadActionRefused) {
                // The task finished between the lookup and the cancel: nothing is left to stop.
            }
        });
    }
}
