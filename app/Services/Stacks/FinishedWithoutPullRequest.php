<?php

namespace App\Services\Stacks;

use App\Enums\TaskStatus;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;

/**
 * Says that a sub-thread is finished for good although nobody can merge a pull request of it. Everything that waits for
 * all sub-threads, such as the test of all parts and the message that all of it is ready, asks here, leaves such a
 * sub-thread out and names the reason.
 */
final class FinishedWithoutPullRequest
{
    /**
     * The end of a sentence that starts with the name of the sub-thread, or null when its pull request is open, merged or still to come.
     */
    public static function reason(Thread $subThread): ?string
    {
        if (! $subThread->opens_pull_request || ThreadTurns::activeTurn($subThread) !== null) {
            return null;
        }

        $rows = $subThread->repositories()->get()->filter(fn (ThreadRepository $row): bool => $row->isChangesRepo());

        if ($rows->contains(fn (ThreadRepository $row): bool => $row->pull_request_state === 'closed') && $rows->every(fn (ThreadRepository $row): bool => in_array($row->pull_request_state, [null, 'closed'], true))) {
            return 'has no open pull request, because a person closed it';
        }

        $hasWork = $subThread->unpushed_commits_error !== null
            || $rows->contains(fn (ThreadRepository $row): bool => $row->pull_request_url !== null || $row->last_pushed_sha !== null);

        return ! $hasWork && $subThread->headTask()?->status === TaskStatus::Success ? 'needed no change' : null;
    }

    /**
     * Whether the pull request of this sub-thread is still to come.
     *
     * @param  Collection<int, int>  $threadIdsWithPullRequest  the threads whose pull request is open or merged
     */
    public static function isPullRequestToCome(Thread $subThread, Collection $threadIdsWithPullRequest): bool
    {
        return $subThread->opens_pull_request && ! $threadIdsWithPullRequest->contains($subThread->id) && self::reason($subThread) === null;
    }

    /**
     * One sentence for each of them, such as "Docs needed no change."
     *
     * @param  iterable<Thread>  $subThreads
     */
    public static function sentences(iterable $subThreads): string
    {
        return Collection::make($subThreads)
            ->filter(fn (Thread $subThread): bool => self::reason($subThread) !== null)
            ->map(fn (Thread $subThread): string => $subThread->shortName() . ' ' . self::reason($subThread) . '.')
            ->implode(' ');
    }
}
