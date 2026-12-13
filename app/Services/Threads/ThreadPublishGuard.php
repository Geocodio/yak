<?php

namespace App\Services\Threads;

use App\Enums\ThreadVisibility;
use App\Models\Thread;
use Illuminate\Validation\ValidationException;

/**
 * Opening a pull request from a thread publishes its branch and a description
 * written from the conversation, so anything not visible to the whole team
 * needs an explicit acknowledgement first. A child follows its root.
 */
class ThreadPublishGuard
{
    public const string ACKNOWLEDGEMENT_KEY = 'acknowledged_private_publish';

    public const string MESSAGE = 'This thread is private. Opening a pull request publishes its branch and a description written from the private conversation to GitHub.';

    public static function requiresAcknowledgement(Thread $thread): bool
    {
        return $thread->effectiveVisibility() !== ThreadVisibility::Team;
    }

    /**
     * A sub-thread of a private family publishes nothing until its owner confirmed the publish once, on the thread itself
     * or on the main thread for the whole family. A main thread is held back by having no branch, not by this.
     */
    public static function holdsBack(Thread $thread): bool
    {
        return $thread->isChild()
            && self::requiresAcknowledgement($thread)
            && $thread->publish_acknowledged_at === null
            && $thread->rootThread()->publish_acknowledged_at === null;
    }

    /**
     * Records the owner's confirmation so the sub-threads it covers may push.
     */
    public static function acknowledge(Thread $thread): void
    {
        if (self::requiresAcknowledgement($thread) && $thread->publish_acknowledged_at === null) {
            $thread->forceFill(['publish_acknowledged_at' => now(), 'unpushed_commits_error' => null, 'unpushed_commits_attempts' => 0, 'unpushed_commits_at' => null])->save();
        }
    }

    /**
     * @throws ValidationException
     */
    public static function assertAcknowledged(Thread $thread, bool $acknowledged): void
    {
        if (self::requiresAcknowledgement($thread) && ! $acknowledged) {
            throw ValidationException::withMessages([self::ACKNOWLEDGEMENT_KEY => self::MESSAGE]);
        }
    }
}
