<?php

namespace App\Http\Resources\Redesign;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadWalkthrough;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\FinishedWithoutPullRequest;
use Illuminate\Support\Collection;

/**
 * What a person still has to look at before the work is done. The array shape is the source of truth for `ChecklistItem` in `resources/js/types/redesign.ts`.
 *
 * `href` is a web address for a page outside the thread (the pull request, the recording) and a fragment (`#preview`, `#files`, `#question`) for a panel of this page. It is null when the page does not exist yet, and the item then has no button.
 * `threadId` is the thread whose panel shows it: the sub-thread that did the work, or the thread itself. The list ends with the last open pull request, when nothing is left to merge and no part still works on one.
 *
 * @phpstan-type ChecklistItem array{position: int, text: string, target: 'preview'|'files'|'pull_request'|'walkthrough'|'question', repo: ?string, threadId: string, href: ?string, isDone: bool, doneBy: ?string}
 */
final class ThreadChecklistData
{
    /**
     * @return list<ChecklistItem>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $items = $thread->plan->checklist ?? [];

        if ($items === [] || ! $thread->isOpen()) {
            return [];
        }

        $family = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->orWhere('root_thread_id', $thread->id)->orderBy('id')->get(['id', 'public_id', 'repo', 'status', 'sandbox_state', 'open_questions', 'opens_pull_request', 'unpushed_commits_error'])->keyBy('id');
        $rows = ThreadRepository::query()->whereIn('thread_id', $family->keys())->where('role', '!=', 'context')->orderBy('id')->get();
        $pullRequests = $rows->whereNotNull('pull_request_number');

        if ($pullRequests->isNotEmpty() && $pullRequests->every(fn (ThreadRepository $row): bool => in_array($row->pull_request_state, ['merged', 'closed'], true)) && ! self::isWorkLeft($thread, $family, $pullRequests)) {
            return [];
        }

        $names = User::query()->whereKey(array_filter(array_column($items, 'doneByUserId')))->pluck('name', 'id');
        $result = [];

        foreach ($items as $index => $item) {
            $worker = self::worker($thread, $item['target'], $item['repo'], $family, $rows);
            $result[] = [
                'position' => $index + 1,
                'text' => $item['text'],
                'target' => $item['target'],
                'repo' => $item['repo'],
                'threadId' => $worker->public_id,
                'href' => self::href($thread, $worker, $item['target'], $item['repo'], $family, $rows),
                'isDone' => $item['doneAt'] !== null,
                'doneBy' => $item['doneByUserId'] === null ? null : ($names[$item['doneByUserId']] ?? null),
            ];
        }

        /** @var list<ChecklistItem> $result */
        return $result;
    }

    /**
     * Whether a part of the work still gets its pull request, after every pull request that exists is merged or closed.
     *
     * @param  Collection<int, Thread>  $family
     * @param  Collection<int, ThreadRepository>  $pullRequests
     */
    private static function isWorkLeft(Thread $thread, Collection $family, Collection $pullRequests): bool
    {
        $withPullRequest = $pullRequests->where('pull_request_state', '!=', 'closed')->pluck('thread_id');

        return $family->contains(fn (Thread $member): bool => $member->isOpen() && FinishedWithoutPullRequest::isPullRequestToCome($member, $withPullRequest))
            || $thread->plan?->currentParts()->contains('child_thread_id', null) === true;
    }

    /**
     * The thread that has what the item is about: the one that worked in its repository, else the first one with
     * changes. A preview needs a sandbox that still exists.
     *
     * @param  Collection<int, Thread>  $family
     * @param  Collection<int, ThreadRepository>  $rows
     */
    private static function worker(Thread $thread, string $target, ?string $repo, Collection $family, Collection $rows): Thread
    {
        $hasNoSandbox = $family->whereIn('sandbox_state', [ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed]);
        $row = $rows
            ->filter(fn (ThreadRepository $row): bool => $row->pull_request_number !== null || $row->last_pushed_sha !== null || $row->changed_files > 0)
            ->filter(fn (ThreadRepository $row): bool => $target !== 'preview' || ! $hasNoSandbox->has($row->thread_id))
            ->sortBy(fn (ThreadRepository $row): array => [$repo !== null && $row->repo !== $repo, $row->thread_id !== $thread->id, $row->id])
            ->first();

        return $family->get($row->thread_id ?? $thread->id, $thread);
    }

    /**
     * @param  Collection<int, Thread>  $family
     * @param  Collection<int, ThreadRepository>  $rows
     */
    private static function href(Thread $thread, Thread $worker, string $target, ?string $repo, Collection $family, Collection $rows): ?string
    {
        return match ($target) {
            'pull_request' => $rows->first(fn (ThreadRepository $row): bool => $row->pull_request_url !== null && ($repo === null || $row->repo === $repo))?->pull_request_url,
            'preview' => $worker->hasRepository() ? '#preview' : null,
            'files' => $worker->hasRepository() ? '#files' : null,
            'question' => $family->contains(fn (Thread $member): bool => ($member->open_questions ?? []) !== []) ? '#question' : null,
            'walkthrough' => self::walkthroughUrl($thread) ?? self::walkthroughUrl($worker),
            default => null,
        };
    }

    private static function walkthroughUrl(Thread $thread): ?string
    {
        $taskId = ThreadWalkthrough::query()->where('thread_id', $thread->id)->whereNull('archived_at')->latest('id')->value('yak_task_id');
        $task = $taskId === null ? null : YakTask::query()->find($taskId);

        return $task === null ? null : route('walkthroughs.show', $task);
    }
}
