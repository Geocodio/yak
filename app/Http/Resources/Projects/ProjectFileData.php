<?php

namespace App\Http\Resources\Projects;

use App\Models\Artifact;
use App\Models\ProjectFile;

/**
 * A project file as a card or a row shows it. The array shape is the source of truth for `ProjectFileRef` in
 * `resources/js/types/projects.ts`.
 *
 * @phpstan-type ProjectFileRef array{id: string, name: string, kind: string, version: int, url: string, updatedAt: string}
 */
final class ProjectFileData
{
    /**
     * @return ProjectFileRef
     */
    public static function for(ProjectFile $file, string $projectId): array
    {
        return [
            'id' => $file->public_id,
            'name' => $file->name,
            'kind' => (new Artifact(['filename' => $file->name]))->sharedKind(),
            'version' => $file->current_version,
            'url' => route('projects.files.show', ['project' => $projectId, 'file' => $file->public_id, 'version' => $file->current_version]),
            'updatedAt' => $file->updated_at->toIso8601String(),
        ];
    }
}
