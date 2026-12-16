<?php

namespace App\Jobs\Threads;

use App\Channels\Slack\CoOwnerMessenger;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerTagging;
use App\Services\CoOwner\CoOwnerTaggingException;
use App\Services\Threads\ThreadTasks;
use Throwable;

/**
 * The requester's answer to the early warning: tag a co-owner (checking their write access on GitHub) or decline to,
 * then update the Slack message that shows the warning.
 */
class AnswerThreadEarlyWarningJob extends ThreadActionJob
{
    public const TAG = 'tag';

    public const DECLINE = 'decline';

    public function __construct(int $actionRunId, public readonly ?int $threadId, public readonly int $userId, public readonly string $action, public readonly ?int $coOwnerUserId = null, public readonly ?int $taskId = null)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not save your answer. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $actor = User::query()->findOrFail($this->userId);
        $task = $this->taskId !== null
            ? YakTask::query()->withoutGlobalScopes()->findOrFail($this->taskId)
            : $this->threadTask(Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId));
        $root = $task?->rootTask();

        if ($root === null) {
            $run->fail('This thread has nothing to answer.');

            return;
        }

        try {
            if ($this->action === self::TAG) {
                $run->heartbeat('Checking their access on GitHub');
                app(CoOwnerTagging::class)->tag($root, User::query()->findOrFail($this->coOwnerUserId), $actor, guard: $this->requireUndecided(...));
            } else {
                app(CoOwnerTagging::class)->decline($root, $actor, guard: $this->requireUndecided(...));
            }
        } catch (CoOwnerTaggingException $exception) {
            // Repeating the answer already given is a success, as it was on the app's routes.
            if ($exception->reason === CoOwnerTaggingException::ALREADY_DECIDED && $this->isAnswered($root)) {
                $run->succeed(['sentence' => 'Already done.']);

                return;
            }

            $run->forceFill(['result' => ['reason' => $exception->reason]])->save();
            $run->fail($exception->getMessage());

            return;
        }

        $run->heartbeat('Updating the message in Slack');

        try {
            app(CoOwnerMessenger::class)->updateEarlyWarning($root->fresh() ?? $root);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Runs under the row lock: a task with no early warning has nothing to answer, and an answer already given stays.
     */
    private function requireUndecided(YakTask $root): void
    {
        $warning = $root->early_warning;

        if ($warning === null) {
            throw new ThreadActionRefused('not_found', 'There is no early warning to answer.', [], 404);
        }

        if (in_array($warning['state'] ?? 'shown', ['tagged', 'declined'], true)) {
            throw CoOwnerTaggingException::alreadyDecided();
        }
    }

    private function threadTask(Thread $thread): ?YakTask
    {
        return ThreadTasks::coOwnerTask($thread) ?? ThreadTasks::head($thread);
    }

    private function isAnswered(YakTask $root): bool
    {
        $fresh = $root->fresh();
        $state = $this->action === self::TAG ? 'tagged' : 'declined';

        return ($fresh?->early_warning['state'] ?? null) === $state
            && ($this->action !== self::TAG || $fresh?->tagged_co_owner_user_id === $this->coOwnerUserId);
    }
}
