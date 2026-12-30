<?php

namespace App\Jobs\Projects;

use App\Enums\ThreadSandboxState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\ThreadActionJob;
use App\Models\ActionRun;
use App\Models\ProjectFileUse;
use App\Models\Thread;
use App\Services\Projects\ProjectSandbox;

/**
 * "Try again" for the project files that did not open in the sandbox of a thread.
 */
class DeliverProjectFilesJob extends ThreadActionJob
{
    public const string KIND = 'project-files.deliver';

    public function __construct(int $actionRunId, public readonly int $threadId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'The file did not open this time either. The project still has it.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);

        if ($thread->sandbox_state !== ThreadSandboxState::Running) {
            throw ThreadActionRefused::because(ThreadActionRefused::NO_SANDBOX, 'The sandbox of this thread sleeps now. Yak opens the file with your next message.');
        }

        app(ProjectSandbox::class)->bringUpToDate($thread, isForMessage: false);

        if (ProjectFileUse::query()->where('thread_id', $thread->rootThread()->id)->whereNotNull('failed_at')->exists()) {
            throw ThreadActionRefused::because('file_not_opened', $this->failureMessage());
        }

        $run->succeed();
    }
}
