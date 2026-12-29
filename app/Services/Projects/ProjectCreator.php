<?php

namespace App\Services\Projects;

use App\DataTransferObjects\LinearProjectSnapshot;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Makes and renames projects. Two projects that people name never share a name; a project that comes from Linear keeps
 * the name it has there.
 */
class ProjectCreator
{
    /**
     * @throws ValidationException when a project has that name already
     */
    public function create(string $name, User $creator): Project
    {
        return $this->withFreeName($name, null, fn (string $free): Project => Project::query()->create(['name' => $free, 'created_by_user_id' => $creator->id]));
    }

    /**
     * @throws ValidationException when another project has that name already
     */
    public function rename(Project $project, string $name): void
    {
        $this->withFreeName($name, $project, fn (string $free): bool => $project->update(['name' => $free]));
    }

    /**
     * The project of a Linear project. Two events that name a new one at the same time get the same project.
     */
    public function forLinear(LinearProjectSnapshot $linear, ?User $creator): Project
    {
        return Project::query()->createOrFirst(['linear_project_id' => $linear->id], [
            'name' => $linear->name,
            'linear_name' => $linear->name,
            'linear_url' => $linear->url,
            'linear_status_type' => $linear->statusType,
            'created_by_user_id' => $creator?->id,
        ]);
    }

    /**
     * @template Result
     *
     * @param  callable(string): Result  $save
     * @return Result
     */
    private function withFreeName(string $name, ?Project $except, callable $save): mixed
    {
        $name = trim($name);

        // Two people who press Create at the same moment are answered one after the other.
        return Cache::lock('projects:name:' . hash('sha256', mb_strtolower($name)), 10)->block(5, function () use ($name, $except, $save): mixed {
            $taken = Project::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))->first();

            if ($taken !== null) {
                throw ValidationException::withMessages(['name' => $taken->isClosed()
                    ? "\"{$taken->name}\" exists already. It is closed, and new work opens it again."
                    : "\"{$taken->name}\" exists already.", 'existing' => $taken->public_id]);
            }

            return $save($name);
        });
    }
}
