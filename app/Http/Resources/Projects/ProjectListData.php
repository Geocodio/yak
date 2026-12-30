<?php

namespace App\Http\Resources\Projects;

use App\Enums\ThreadStatus;
use App\Models\Project;
use App\Models\ProjectPin;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Projects\LinearProjects;
use App\Services\Remote\RemoteRead;

/**
 * Every project for "All projects" and for the menus that pick one. The page searches in it, so an answer comes with
 * each key. How many threads wait for the viewer is in the sidebar's list already. The array shape is the source of
 * truth for `ProjectList` in `resources/js/types/projects.ts`.
 *
 * shortcut: the whole list goes to the page, which is right for some hundreds of projects; search on the server above that.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 *
 * @phpstan-type ProjectRow array{id: string, name: string, tone: int, isClosed: bool, isPinned: bool, linearNumber: string|null, linearName: string|null, openThreadCount: int, issueKeys: list<string>}
 */
final class ProjectListData
{
    /**
     * @return array{projects: list<ProjectRow>, linear: FetchedData|null}
     */
    public static function for(User $viewer, bool $isRetry = false): array
    {
        $projects = Project::query()->orderBy('name')->orderBy('id')->get();
        $pinnedIds = ProjectPin::query()->where('user_id', $viewer->id)->pluck('project_id')->flip();
        $openThreads = fn () => Thread::query()->withoutVisibilityScope()->visibleTo($viewer)->whereNull('threads.parent_thread_id')->where('threads.status', ThreadStatus::Open)->whereNotNull('threads.project_id');
        $counts = $openThreads()->toBase()->selectRaw('threads.project_id, count(*) as open_count')->groupBy('threads.project_id')->pluck('open_count', 'project_id');
        $keys = ThreadLinearIssue::query()
            ->join('threads', 'threads.id', '=', 'thread_linear_issues.thread_id')
            ->whereIn('threads.id', $openThreads()->select('threads.id'))
            ->get(['threads.project_id as project_id', 'thread_linear_issues.identifier'])
            ->groupBy('project_id');

        $rows = [];

        foreach ($projects as $project) {
            $rows[] = [
                ...ProjectRefData::for($project),
                'isPinned' => $pinnedIds->has($project->id),
                'linearNumber' => $project->linear_number,
                'linearName' => $project->linear_name,
                'openThreadCount' => (int) $counts->get($project->id, 0),
                'issueKeys' => array_values(array_map(strval(...), $keys->get($project->id, collect())->pluck('identifier')->unique()->all())),
            ];
        }

        return ['projects' => $rows, 'linear' => self::linear($viewer, $projects->pluck('linear_project_id')->filter()->all(), $isRetry)];
    }

    /**
     * The Linear projects that Yak has no project for.
     *
     * @param  array<int, string>  $knownIds
     * @return FetchedData|null
     */
    private static function linear(User $viewer, array $knownIds, bool $isRetry): ?array
    {
        $fetched = app(LinearProjects::class)->read($viewer, $isRetry);

        if ($fetched === null || $fetched['data'] === null) {
            return $fetched;
        }

        return [...$fetched, 'data' => array_values(array_filter($fetched['data'], fn (array $row): bool => ! in_array($row['id'], $knownIds, true)))];
    }
}
