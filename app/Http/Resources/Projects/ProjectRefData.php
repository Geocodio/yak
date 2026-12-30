<?php

namespace App\Http\Resources\Projects;

use App\Models\Project;

/**
 * A project as a row, a menu or a page names it. `tone` picks its colour and its mark, 0 to 4. The array shape is the
 * source of truth for `ProjectRef` in `resources/js/types/projects.ts`.
 *
 * @phpstan-type ProjectRef array{id: string, name: string, tone: int, isClosed: bool}
 */
final class ProjectRefData
{
    private const int TONES = 5;

    /**
     * @return ProjectRef
     */
    public static function for(Project $project): array
    {
        return ['id' => $project->public_id, 'name' => $project->name, 'tone' => $project->id % self::TONES, 'isClosed' => $project->isClosed()];
    }
}
