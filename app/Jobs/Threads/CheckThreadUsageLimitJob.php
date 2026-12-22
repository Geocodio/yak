<?php

namespace App\Jobs\Threads;

use App\Enums\ThreadBlockReason;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\ClaudeAccounts\UsageLimitCheck;

/**
 * "Check again" on the usage limit notice: asks Claude now whether the thread's account is still at its limit.
 */
class CheckThreadUsageLimitJob extends ThreadActionJob
{
    public const KIND = 'thread.check-usage-limit';

    public function __construct(int $actionRunId, public readonly int $threadId)
    {
        parent::__construct($actionRunId);
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->find($this->threadId);

        if ($thread?->blocked_reason !== ThreadBlockReason::UsageLimit || $thread->claudeAccount === null) {
            return;
        }

        $isStillAtLimit = app(UsageLimitCheck::class)->isStillAtLimit($thread->claudeAccount);

        $isStillAtLimit === null ? $run->fail($this->failureMessage()) : $run->succeed(['isStillAtLimit' => $isStillAtLimit]);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not check the limit. Try again.';
    }
}
