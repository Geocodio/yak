<?php

namespace App\Http\Resources\Projects;

use App\Enums\ProjectMoveState;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\ProjectMove;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Projects\LinearProjects;
use App\Services\Projects\ProjectFiles;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;

/**
 * What the thread page says about the project of the thread: where it is, what it uses and gave, and what its owner must
 * answer. The array shape is the source of truth for `ThreadProject` in `resources/js/types/projects.ts`.
 *
 * @phpstan-import-type ProjectRef from ProjectRefData
 */
final class ThreadProjectData
{
    /**
     * @param  Collection<int, ThreadLinearIssue>  $tickets  the tickets of the family, the oldest first
     * @return array<string, mixed>
     */
    public static function for(Thread $thread, User $viewer, Collection $tickets): array
    {
        $root = $thread->rootThread();
        $project = $root->project;
        $canMove = ! $thread->isChild() && $thread->isOpen() && ($root->visibility !== ThreadVisibility::Private || app(ThreadAccess::class)->isOwner($viewer, $root));

        return [
            'current' => $project === null ? null : ProjectRefData::for($project),
            'canMove' => $canMove,
            'question' => $canMove ? self::question($root, $viewer) : null,
            'offer' => $canMove && $project === null ? self::offer($tickets->last()) : null,
            'lastMoveId' => $canMove && $project !== null ? self::lastMoveId($root, $viewer) : null,
            ...($project === null ? [] : [
                'position' => $thread->isChild() ? null : self::position($project, $root, $viewer),
                ...self::files($project, $root, $viewer),
                'decisions' => ProjectPageData::decisions($project, $viewer),
                'keptSources' => $project->decisions()->where('thread_id', $root->id)->whereNotNull('source_key')->pluck('source_key')->all(),
                'linearFailingSince' => $project->linear_project_id === null ? null : LinearProjects::failingSince()?->toIso8601String(),
            ]),
        ];
    }

    /**
     * Somebody else moved the ticket of a private thread, and its owner decides whether the thread follows.
     *
     * @return array{id: string, projectName: string, issueKey: string|null, byName: string|null}|null
     */
    private static function question(Thread $root, User $viewer): ?array
    {
        $move = $root->visibility !== ThreadVisibility::Private ? null : ProjectMove::query()->with(['toProject', 'actor:id,name'])->where('thread_id', $root->id)->where('state', ProjectMoveState::Asking)->latest('id')->first();
        $name = $move === null ? null : ($move->toProject->name ?? $move->linear_project['name'] ?? null);

        return $move === null || $name === null ? null : ['id' => $move->public_id, 'projectName' => $name, 'issueKey' => $move->issue_identifier, 'byName' => ProjectPageData::nameFor($move->actor, $viewer)];
    }

    /**
     * The open Linear project of the newest ticket, when Yak has no project for it.
     *
     * @return array{issueKey: string, name: string}|null
     */
    private static function offer(?ThreadLinearIssue $row): ?array
    {
        return $row?->linear_project_id === null || ! $row->is_linear_project_offered || Project::query()->where('linear_project_id', $row->linear_project_id)->exists()
            ? null
            : ['issueKey' => $row->identifier, 'name' => (string) $row->linear_project_name];
    }

    /** The last move, while Undo can still take it back. */
    private static function lastMoveId(Thread $root, User $viewer): ?string
    {
        $move = ProjectMove::query()->where('thread_id', $root->id)->where('state', '!=', ProjectMoveState::Declined)->latest('id')->first();

        return $move?->state === ProjectMoveState::Done && $move->to_project_id === $root->project_id && (! $move->was_private || app(ThreadAccess::class)->isOwner($viewer, $root)) ? $move->public_id : null;
    }

    /**
     * Where the thread stands among the open threads of the project, in the order of the project page.
     *
     * @return array{index: int, total: int, previousId: string|null, nextId: string|null}|null
     */
    private static function position(Project $project, Thread $root, User $viewer): ?array
    {
        $ids = Thread::query()->withoutVisibilityScope()->visibleTo($viewer)
            ->whereNull('threads.parent_thread_id')
            ->where('threads.project_id', $project->id)
            ->where('threads.status', ThreadStatus::Open)
            ->orderByDesc('threads.created_at')->orderByDesc('threads.id')
            ->pluck('threads.public_id')->values()->all();
        $index = array_find_key($ids, fn (mixed $id): bool => $id === $root->public_id);

        return ! is_int($index) ? null : ['index' => $index + 1, 'total' => count($ids), 'previousId' => $ids[$index - 1] ?? null, 'nextId' => $ids[$index + 1] ?? null];
    }

    /**
     * @return array<string, mixed>
     */
    private static function files(Project $project, Thread $root, User $viewer): array
    {
        $files = app(ProjectFiles::class)->readableIn($root);
        $uses = ProjectFileUse::query()->with('thread')->whereIn('project_file_id', $files->modelKeys())->get()->groupBy('project_file_id');
        $otherIds = $uses->flatten()->pluck('thread_id')->merge($files->pluck('thread_id'))->filter()->unique();
        $visible = Thread::query()->withoutVisibilityScope()->visibleTo($viewer)->whereIn('threads.id', $otherIds)->pluck('threads.title', 'threads.id');
        $files->loadMissing('versions');
        $used = [];
        $gave = [];

        foreach ($files as $file) {
            /** @var Collection<int, ProjectFileUse> $all */
            $all = $uses->get($file->id, collect());
            $own = $all->firstWhere('thread_id', $root->id);

            if ($own?->given_version !== null) {
                $readers = $all->filter(fn (ProjectFileUse $use): bool => $use->thread_id !== $root->id && $use->read_version !== null);
                $gave[] = [...ProjectFileData::for($file, $project->public_id), 'usedByTitle' => $readers->map(fn (ProjectFileUse $use): ?string => $visible->get($use->thread_id))->filter()->first(), 'usedByCount' => $readers->count()];
            } elseif ($own !== null && ($own->read_version !== null || $own->failed_at !== null)) {
                $used[] = self::used($file, $own, $project, $visible);
            }
        }

        return ['uses' => $used, 'gave' => $gave, 'otherFileCount' => $files->count() - count($used) - count($gave)];
    }

    /**
     * @param  Collection<int|string, mixed>  $visible  titles by thread id
     * @return array<string, mixed>
     */
    private static function used(ProjectFile $file, ProjectFileUse $own, Project $project, Collection $visible): array
    {
        $writerId = $file->versions->last()?->thread_id;
        $hasNewVersion = $own->failed_at === null && $own->read_version !== null && $own->read_version < $file->current_version;

        return [
            ...ProjectFileData::for($file, $project->public_id),
            'fromTitle' => $visible->get($hasNewVersion ? $writerId : $file->thread_id),
            'hasNewVersion' => $hasNewVersion,
            // Whether the new version lies in the sandbox already, so Claude reads it without another message.
            'isNewVersionDelivered' => $hasNewVersion && ($own->delivered_version ?? 0) >= $file->current_version,
            'readUrl' => $own->read_version === null ? null : route('projects.files.show', ['project' => $project->public_id, 'file' => $file->public_id, 'version' => $own->read_version]),
            'hasFailed' => $own->failed_at !== null,
        ];
    }
}
