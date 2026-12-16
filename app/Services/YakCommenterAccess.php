<?php

namespace App\Services;

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadAccess;

/**
 * What a person who writes `/yak` on a pull request may make Yak do, and which
 * thread their message belongs to.
 *
 * Yak changes code on request only for the people the pull request belongs to:
 * its author, and the owner of the thread that owns it. Everyone else Yak lets
 * in still gets an answer, and a change only when their message clearly asks
 * for one. The owner of a guest thread (one a summon opened on a pull request
 * Yak had no thread for) does not count: the pull request is not theirs.
 */
class YakCommenterAccess
{
    public function __construct(
        private readonly YakChangeDecision $decision,
        private readonly ThreadAccess $access,
    ) {}

    /**
     * Whether Yak may change code for this message. Asks the classifier only when
     * the commenter is not privileged.
     */
    public function mayChange(string $login, ?string $prAuthorLogin, ?Thread $thread, string $text): bool
    {
        return $this->isPrivileged($login, $prAuthorLogin, $thread) || $this->decision->asksForChange($text);
    }

    public function isPrivileged(string $login, ?string $prAuthorLogin, ?Thread $thread): bool
    {
        if ($login === '') {
            return false;
        }

        if ($prAuthorLogin !== null && strcasecmp($login, $prAuthorLogin) === 0) {
            return true;
        }

        if ($thread === null || $this->isGuestThread($thread)) {
            return false;
        }

        $ownerId = $thread->effectiveOwnerUserId();
        $ownerLogin = $ownerId === null ? null : User::query()->whereKey($ownerId)->value('github_login');

        return is_string($ownerLogin) && $ownerLogin !== '' && strcasecmp($login, $ownerLogin) === 0;
    }

    /**
     * A thread whose first task is a summon on a pull request Yak did not open.
     */
    public function isGuestThread(Thread $thread): bool
    {
        return YakTask::query()
            ->where('thread_id', $thread->rootThread()->id)
            ->whereNull('parent_task_id')
            ->where('targets_external_pr', true)
            ->exists();
    }

    /**
     * Whether the comment must go to the pull request's guest thread instead of
     * this one: the thread is itself a guest thread, or it is private and the
     * commenter cannot see it. The commenter is matched by GitHub account id; the
     * login counts only when the payload has no id, so a renamed or reused login
     * never opens a private thread.
     *
     * @param  array<string, mixed>  $commenter  the webhook `user` object
     */
    public function belongsOnGuestThread(array $commenter, Thread $thread): bool
    {
        if ($this->isGuestThread($thread)) {
            return true;
        }

        if (! $thread->isPrivate()) {
            return false;
        }

        $userId = (int) ($commenter['id'] ?? 0);
        $login = (string) ($commenter['login'] ?? '');
        $user = $userId > 0
            ? User::query()->where('github_id', $userId)->first()
            : ($login !== '' ? User::query()->where('github_login', $login)->first() : null);

        return ! $this->access->canSee($user, $thread);
    }
}
