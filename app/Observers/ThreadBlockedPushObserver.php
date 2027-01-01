<?php

namespace App\Observers;

use App\Enums\ThreadBlockReason;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;

/**
 * Pushes when a thread becomes blocked on something only a person can fix.
 * Waiting states need nothing from anyone and stay silent.
 */
class ThreadBlockedPushObserver
{
    public function __construct(private readonly ThreadPush $push, private readonly PushRecipients $recipients, private readonly UsageLimitNotice $usageLimitNotice) {}

    public function updated(Thread $thread): void
    {
        $reason = $thread->blocked_reason;

        if ($reason === null || ! $thread->wasChanged('blocked_reason')) {
            return;
        }

        $body = match ($reason) {
            ThreadBlockReason::UsageLimit => 'The thread hit its usage limit. Messages you send now start when it resets.',
            ThreadBlockReason::CredentialExposure => 'A credential may have been exposed. Open the thread to review.',
            ThreadBlockReason::RestoreFailed => $thread->isChild() && ! $thread->runs()->exists() ? 'The sub-thread could not start. Open it to try again.' : 'The thread could not be restored. Open it to retry.',
            ThreadBlockReason::ServerUnreachable => 'The server of the sandbox does not answer. Open the thread to wait or to rebuild on another server.',
            ThreadBlockReason::RepositoryBecamePublic => 'The repo is public on GitHub now, so Yak stopped this thread. Start a new thread to go on.',
            default => null,
        };

        if ($body !== null) {
            $this->push->send(PushEvent::NeedsYou, $thread, $this->recipients->forBlockedThread($thread), $body, "thread-{$thread->id}-blocked");
        }

        if ($reason === ThreadBlockReason::UsageLimit) {
            $this->notifyUsageLimit($thread);
        }
    }

    private function notifyUsageLimit(Thread $thread): void
    {
        $account = $thread->claudeAccount;

        if ($account === null) {
            return;
        }

        $driverId = $thread->runs()->whereNotNull('driver_user_id')->latest('id')->value('driver_user_id');
        $this->usageLimitNotice->send($account, $account->usage_limit_resets_at, $driverId === null ? null : User::query()->find((int) $driverId));
    }
}
