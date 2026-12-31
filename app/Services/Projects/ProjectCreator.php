<?php

namespace App\Services\Projects;

use App\DataTransferObjects\LinearProjectSnapshot;
use App\Models\Project;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes and renames projects. Two projects that people name never share a name; a project that comes from Linear keeps
 * the name it has there.
 */
class ProjectCreator
{
    /**
     * @param  (Closure(Project): void)|null  $complete  what has to happen with the project or not at all. It runs here, because the
     *                                                   name must stay locked until the project is saved for others to see.
     *
     * @throws ValidationException when a project has that name already
     */
    public function create(string $name, User $creator, ?Closure $complete = null): Project
    {
        return $this->withFreeName($name, null, fn (string $free): Project => DB::transaction(function () use ($free, $creator, $complete): Project {
            $project = Project::query()->create(['name' => $free, 'created_by_user_id' => $creator->id]);
            $complete?->__invoke($project);

            return $project;
        }));
    }

    /**
     * @throws ValidationException when another project has that name already
     */
    public function rename(Project $project, string $name): void
    {
        $this->withFreeName($name, $project, fn (string $free): bool => $project->update(['name' => $free]));
    }

    /**
     * The project of a Linear project. Two events that name a new one at the same time get the same project: the slower
     * one waits for the row of the other. MariaDB refuses that read when the transaction began before the row was there,
     * so a caller with a transaction of its own gives it more than one attempt.
     */
    public function forLinear(LinearProjectSnapshot $linear, ?User $creator): Project
    {
        $isSameProject = fn () => Project::query()->where('linear_project_id', $linear->id);

        try {
            return $isSameProject()->first() ?? DB::transaction(fn (): Project => Project::query()->create([
                'linear_project_id' => $linear->id,
                'name' => $linear->name,
                'linear_name' => $linear->name,
                'linear_url' => $linear->url,
                'linear_status_type' => $linear->statusType,
                'created_by_user_id' => $creator?->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            return $isSameProject()->lockForUpdate()->firstOrFail();
        }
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
