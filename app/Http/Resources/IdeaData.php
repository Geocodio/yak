<?php

namespace App\Http\Resources;

use App\Enums\IdeaState;
use App\Enums\ThreadListStatus;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadWaits;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One idea on the Ideas page. The array shape is the source of truth for `Idea` in `resources/js/types/ideas.ts`.
 *
 * `ownerName` is null for the viewer's own idea, and `byName` of a rest when the viewer asked for it or nobody is known.
 * `state` is a value of {@see IdeaState}. `asks` is what the idea waits for from a person, in the words of the thread list.
 *
 * @phpstan-type Rest array{until: ?string, since: string, isMine: bool, byName: ?string}
 * @phpstan-type Idea array{id: string, title: string, coverUrl: ?string, ownerName: ?string, state: string, isWorking: bool, isClosed: bool, asks: ?string, rest: ?Rest, touchedAt: string}
 */
final class IdeaData
{
    /** The picture of an idea on the Ideas page. The agent keeps it up to date and does not speak of it. */
    public const string COVER = 'idea-cover.png';

    /**
     * The ideas of one page, with a fixed number of queries.
     *
     * @param  Collection<int, Thread>  $ideas
     * @return list<Idea>
     */
    public static function list(Collection $ideas, User $viewer): array
    {
        if ($ideas->isEmpty()) {
            return [];
        }

        (new EloquentCollection($ideas->all()))->loadMissing('owner:id,name', 'ideaRestedBy:id,name');
        $covers = self::covers($ideas);
        $statuses = ThreadList::statusesFor(Thread::query()->withoutGlobalScopes()->whereKey($ideas->pluck('id')->all())->select('threads.*')->addSelect(['latest_run_id' => ThreadList::latestRunId()])->get());
        $waits = ThreadWaits::for($ideas, $viewer);

        return array_values($ideas->map(fn (Thread $idea): array => [
            'id' => $idea->public_id,
            'title' => Str::limit($idea->title, 120),
            'coverUrl' => $covers[$idea->id] ?? null,
            'ownerName' => $idea->owner_user_id === $viewer->id ? null : $idea->owner?->name,
            'state' => IdeaState::of($idea)->value,
            'isWorking' => ($statuses[$idea->id] ?? null) === ThreadListStatus::Running->value,
            'isClosed' => ! $idea->isOpen(),
            'asks' => $waits[$idea->id]['text'] ?? null,
            'rest' => self::rest($idea, $viewer),
            'touchedAt' => ($idea->last_activity_at ?? $idea->created_at)?->toIso8601String() ?? '',
        ])->all());
    }

    /**
     * @return Rest|null
     */
    public static function rest(Thread $idea, User $viewer): ?array
    {
        return $idea->idea_rested_at === null ? null : [
            'until' => $idea->idea_rests_until?->toDateString(),
            'since' => $idea->idea_rested_at->toIso8601String(),
            'isMine' => $idea->idea_rested_by_user_id === $viewer->id,
            'byName' => $idea->idea_rested_by_user_id === $viewer->id ? null : $idea->ideaRestedBy?->name,
        ];
    }

    /**
     * The newest cover of each idea, by thread id. The version in the address changes when the picture does.
     *
     * @param  Collection<int, Thread>  $ideas
     * @return array<int, string>
     */
    private static function covers(Collection $ideas): array
    {
        return Artifact::query()->shared()
            ->join('tasks', 'tasks.id', '=', 'artifacts.yak_task_id')
            ->whereIn('tasks.thread_id', $ideas->pluck('id')->all())
            ->where('artifacts.filename', self::COVER)
            ->orderBy('artifacts.id')
            ->with('versions:id,artifact_id,version')
            ->get(['artifacts.*', 'tasks.thread_id as idea_thread_id'])
            ->mapWithKeys(fn (Artifact $cover): array => [(int) $cover->getAttribute('idea_thread_id') => route('shared-files.raw', ['publicId' => $cover->public_id, 'v' => $cover->currentVersion()], false)])
            ->all();
    }
}
