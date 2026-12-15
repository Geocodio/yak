<?php

namespace App\Jobs\Threads;

use App\Channels\Slack\CoOwnerMessenger;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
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

    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $userId, public readonly string $action, public readonly ?int $coOwnerUserId = null)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not save your answer. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $actor = User::query()->findOrFail($this->userId);
        $task = ThreadTasks::coOwnerTask($thread) ?? ThreadTasks::head($thread);
        $root = $task?->rootTask();

        if ($root === null) {
            $run->fail('This thread has nothing to answer.');

            return;
        }

        try {
            if ($this->action === self::TAG) {
                $run->heartbeat('Checking their access on GitHub');
                app(CoOwnerTagging::class)->tag($root, User::query()->findOrFail($this->coOwnerUserId), $actor);
            } else {
                app(CoOwnerTagging::class)->decline($root, $actor);
            }
        } catch (CoOwnerTaggingException $exception) {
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
}
