<?php

namespace App\Http\Resources\Redesign;

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadReopener;

/**
 * Why and when a thread closed. The array shape is the source of truth for `ClosedInfo` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type ClosedInfo array{reason: string, closedAt: string, canReopen: bool, openPullRequests: int, replyUntil: string|null}
 */
final class ThreadClosedData
{
    /**
     * Null while the thread is open. `reason` is a sentence that is shown as it is. `replyUntil` is set while a reply
     * from the viewer opens the thread again, so the page keeps the message box.
     *
     * @return ClosedInfo|null
     */
    public static function for(Thread $thread, User $viewer): ?array
    {
        if ($thread->isOpen()) {
            return null;
        }

        return [
            'reason' => self::reasonSentence($thread->close_reason),
            'closedAt' => ($thread->closed_at ?? $thread->updated_at ?? now())->toIso8601String(),
            'canReopen' => app(ThreadReopener::class)->refusal($thread) === null && app(ThreadAccess::class)->canDrive($viewer, $thread),
            'openPullRequests' => app(ThreadFamilyWork::class)->openPullRequestCount($thread),
            'replyUntil' => app(ThreadAccess::class)->canDrive($viewer, $thread) ? app(ThreadReopener::class)->replyUntil($thread)?->toIso8601String() : null,
        ];
    }

    private static function reasonSentence(?string $reason): string
    {
        return match ($reason) {
            'pr_merged', 'merged' => 'Everything is merged, so this thread is closed.',
            'pr_closed' => 'Its pull requests were closed without merging.',
            'idle', 'terminal' => 'Nobody used it for a while.',
            'manual' => 'A person closed it.',
            'parent_closed' => 'The main thread was closed.',
            'automation_quiet' => 'The automation had nothing to report.',
            'automation_drafted' => 'What it found waits as drafts on the Automations page.',
            'nothing_to_do' => 'Yak found nothing to do.',
            'dropped' => 'It was left out of the plan.',
            'moved' => 'It moved to another thread.',
            default => 'It was closed.',
        };
    }
}
