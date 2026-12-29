<?php

namespace App\Http\Resources;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\IdeaPages;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadRequestStatus;

/**
 * The builds that were started from an idea, oldest first: threads from its start form and sub-threads that Yak started
 * in the talk. The array shape is the source of truth for `IdeaBuild` in `resources/js/types/threads.ts`. `id` is null
 * for a reader who cannot open the build, `title` also when it works in a repository they
 * cannot open, and `text` then says nothing of its pull request. `request` is the
 * file it was started from, and `isOver` says that it closed without a merge, so its request can be built again.
 *
 * @phpstan-type IdeaBuild array{key: string, id: ?string, title: ?string, text: string, tone: string, request: ?string, isOver: bool}
 */
final class ThreadIdeaBuildsData
{
    /**
     * @return list<IdeaBuild>
     */
    public static function for(Thread $idea, User $viewer): array
    {
        $builds = Thread::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('idea_thread_id', $idea->id)
                ->orWhere(fn ($children) => $children->where('parent_thread_id', $idea->id)->where('kind', ThreadKind::Implement)))
            ->with('repositories')->orderBy('id')->get();

        if ($builds->isEmpty()) {
            return [];
        }

        $requests = collect(IdeaPages::requestsOf($idea))->keyBy('filename');
        $keys = ThreadRequestStatus::keysOf(array_values($builds->map(fn (Thread $build): int => $build->id)->all()));
        $rows = [];

        foreach ($builds as $build) {
            $name = $build->idea_request
                ?? collect($build->brief_files ?? [])->first(fn (string $file): bool => IdeaPages::isRequest($file))
                // A sub-thread that names no text can only be of the one there is.
                ?? ($requests->count() === 1 ? (string) $requests->keys()->first() : null);
            $request = $name === null ? null : $requests->get($name);
            $isMerged = $build->repositories->contains(fn (ThreadRepository $row): bool => $row->pull_request_state === 'merged');
            $status = ThreadRequestStatus::describe($keys[$build->id]);
            $canOpen = app(ThreadAccess::class)->canSee($viewer, $build);
            $canSeeRepository = $canOpen || app(RepositoryPeople::class)->canSeeThread($viewer, $build);

            $rows[] = [
                'key' => (string) $build->id,
                'id' => $canOpen ? (string) $build->public_id : null,
                'title' => $canSeeRepository ? ($build->title !== '' ? $build->title : $build->name) : null,
                'text' => ($canSeeRepository ? self::text($build, $status, $isMerged) : $status['label']) . ($request !== null && self::savedAfter($request, $build) ? ', the text changed since' : ''),
                'tone' => $status['key'] === 'closed' && $isMerged ? 'ok' : $status['tone'],
                'request' => $name,
                'isOver' => $status['key'] === 'closed' && ! $isMerged,
            ];
        }

        return $rows;
    }

    /** @param array{key: string, label: string, tone: string} $status */
    private static function text(Thread $build, array $status, bool $isMerged): string
    {
        if ($status['key'] === 'closed') {
            return $isMerged ? 'Merged' : 'Closed without a merge';
        }

        if ($build->blocked_reason === ThreadBlockReason::WaitingForRepository) {
            return 'Waits for its repository';
        }

        $pullRequest = $build->repositories->first(fn (ThreadRepository $row): bool => $row->pull_request_number !== null);

        return match (true) {
            $pullRequest === null => $status['label'],
            $status['key'] === 'done' => "#{$pullRequest->pull_request_number}, " . ($pullRequest->pull_request_state ?? 'open'),
            default => "{$status['label']}, #{$pullRequest->pull_request_number}",
        };
    }

    private static function savedAfter(Artifact $request, Thread $build): bool
    {
        $savedAt = $request->versions->last()->created_at ?? $request->created_at;

        return $savedAt !== null && $build->created_at !== null && $savedAt->greaterThan($build->created_at);
    }
}
