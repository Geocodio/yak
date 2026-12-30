<?php

namespace App\Jobs\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ThreadAccountSwitch;

/**
 * Moves a thread to another Claude account and goes on with what the earlier account stopped.
 */
class SwitchThreadAccountJob extends ThreadActionJob
{
    public const KIND = 'thread.switch-account';

    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $accountId, public readonly int $userId)
    {
        parent::__construct($actionRunId);
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $user = User::query()->find($this->userId);

        if ($thread === null || $user === null) {
            throw ThreadActionRefused::because('account_not_switched', $this->failureMessage());
        }

        app(ThreadAccountSwitch::class)->switch($thread, $this->accountId, $user);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not switch the account. Try again.';
    }
}
