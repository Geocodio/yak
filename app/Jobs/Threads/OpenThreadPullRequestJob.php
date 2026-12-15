<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\PullRequests\OpenPullRequest;

/**
 * "Open pull request": wakes the sandbox, pushes the branch if it is behind and starts the pull request, all off the request.
 */
class OpenThreadPullRequestJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $userId, public readonly bool $acknowledgedPrivatePublish)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not open the pull request. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $user = User::query()->findOrFail($this->userId);

        $run->heartbeat('Pushing the branch to GitHub');
        $outcome = app(OpenPullRequest::class)->open($thread, $user, $this->acknowledgedPrivatePublish);

        $run->succeed(['outcome' => $outcome]);
    }
}
