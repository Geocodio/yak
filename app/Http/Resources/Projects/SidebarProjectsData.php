<?php

namespace App\Http\Resources\Projects;

use App\Enums\ThreadState;
use App\Models\Project;
use App\Models\ProjectPin;
use App\Models\User;

/**
 * "Your projects" in the sidebar: the open ones with an open thread of the viewer, and those the viewer pinned. The
 * array shape is the source of truth for `SidebarProjects` in `resources/js/types/projects.ts`.
 *
 * @phpstan-import-type ProjectRef from ProjectRefData
 *
 * @phpstan-type SidebarProject array{id: string, name: string, tone: int, isClosed: bool, isPinned: bool, waitingCount: int}
 */
final class SidebarProjectsData
{
    /**
     * @param  array<int, array<string, mixed>>  $mineRows  the rows of the viewer's open threads
     * @return array{yours: list<SidebarProject>, openCount: int}
     */
    public static function for(User $viewer, array $mineRows): array
    {
        $waiting = [];

        foreach ($mineRows as $row) {
            if (! isset($row['project'])) {
                continue;
            }

            $id = $row['project']['id'];
            $waiting[$id] = ($waiting[$id] ?? 0) + (self::waitsForViewer($row) ? 1 : 0);
        }

        $pinnedIds = ProjectPin::query()->where('user_id', $viewer->id)->pluck('project_id')->all();
        $projects = $waiting === [] && $pinnedIds === [] ? collect() : Project::query()->open()
            ->where(fn ($query) => $query->whereIn('public_id', array_map(strval(...), array_keys($waiting)))->orWhereIn('id', $pinnedIds))
            ->orderBy('name')
            ->get();

        return [
            'yours' => array_values($projects->map(fn (Project $project): array => [
                ...ProjectRefData::for($project),
                'isPinned' => in_array($project->id, $pinnedIds, true),
                'waitingCount' => $waiting[$project->public_id] ?? 0,
            ])->all()),
            'openCount' => Project::query()->open()->count(),
        ];
    }

    /**
     * Whether the next step of the thread is the viewer's, as the groups "Needs you" and "Your turn" of the list say it.
     *
     * @param  array<string, mixed>  $row
     */
    public static function waitsForViewer(array $row): bool
    {
        return ThreadState::from($row['viewerState'])->isImportant() && ($row['isDusty'] ?? false) === false;
    }
}
