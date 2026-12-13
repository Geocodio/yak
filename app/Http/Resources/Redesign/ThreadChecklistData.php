<?php

namespace App\Http\Resources\Redesign;

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadWalkthrough;
use App\Models\User;
use App\Models\YakTask;

/**
 * What a person still has to look at before the work is done. The array shape is the source of truth for `ChecklistItem` in `resources/js/types/redesign.ts`.
 *
 * `href` is a web address for a page outside the thread (the pull request, the recording) and a fragment (`#preview`, `#files`, `#question`) for a panel of this page. It is null when the page does not exist yet, and the item then has no button.
 *
 * @phpstan-type ChecklistItem array{position: int, text: string, target: 'preview'|'files'|'pull_request'|'walkthrough'|'question', repo: ?string, href: ?string, isDone: bool, doneBy: ?string}
 */
final class ThreadChecklistData
{
    /**
     * @return list<ChecklistItem>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $items = $thread->plan->checklist ?? [];

        if ($items === []) {
            return [];
        }

        $names = User::query()->whereKey(array_filter(array_column($items, 'doneByUserId')))->pluck('name', 'id');
        $rows = ThreadRepository::query()->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->where('root_thread_id', $thread->id)->pluck('id')->prepend($thread->id))->where('role', '!=', 'context')->get();
        $result = [];

        foreach ($items as $index => $item) {
            $result[] = [
                'position' => $index + 1,
                'text' => $item['text'],
                'target' => $item['target'],
                'repo' => $item['repo'],
                'href' => self::href($thread, $item['target'], $item['repo'], $rows),
                'isDone' => $item['doneAt'] !== null,
                'doneBy' => $item['doneByUserId'] === null ? null : ($names[$item['doneByUserId']] ?? null),
            ];
        }

        /** @var list<ChecklistItem> $result */
        return $result;
    }

    /**
     * @param  iterable<ThreadRepository>  $rows
     */
    private static function href(Thread $thread, string $target, ?string $repo, iterable $rows): ?string
    {
        return match ($target) {
            'pull_request' => collect($rows)->first(fn (ThreadRepository $row): bool => $row->pull_request_url !== null && ($repo === null || $row->repo === $repo))?->pull_request_url,
            'preview' => $thread->hasRepository() ? '#preview' : null,
            'files' => $thread->hasRepository() ? '#files' : null,
            'question' => ($thread->open_questions ?? []) !== [] ? '#question' : null,
            'walkthrough' => self::walkthroughUrl($thread),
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
