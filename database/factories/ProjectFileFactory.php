<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectFileVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Storage;

/**
 * @extends Factory<ProjectFile>
 */
class ProjectFileFactory extends Factory
{
    protected $model = ProjectFile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['project_id' => Project::factory(), 'name' => fake()->unique()->slug(2) . '.md', 'repositories' => []];
    }

    /** Saves the text as the next version, with its copy on the artifacts disk. */
    public function containing(string $text): static
    {
        return $this->afterCreating(function (ProjectFile $file) use ($text): void {
            $path = "projects/{$file->project_id}/{$file->public_id}/1";
            Storage::disk('artifacts')->put($path, $text);
            ProjectFileVersion::query()->create(['project_file_id' => $file->id, 'version' => 1, 'path' => $path, 'hash' => hash('sha256', $text), 'bytes' => strlen($text), 'thread_id' => $file->thread_id, 'user_id' => $file->user_id, 'repositories' => $file->repositories]);
        });
    }
}
