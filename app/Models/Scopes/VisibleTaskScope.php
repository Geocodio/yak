<?php

namespace App\Models\Scopes;

use App\Enums\ThreadVisibility;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\DB;

/**
 * Hides the tasks of other people's private threads from a signed-in user, and
 * the tasks in a repository that the user cannot open on GitHub.
 * A task outside any thread follows its repository alone. Jobs and commands, which have
 * no signed-in user, see everything.
 *
 * @implements Scope<YakTask>
 */
class VisibleTaskScope implements Scope
{
    /**
     * @param  Builder<covariant YakTask>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();

        if ($user instanceof User) {
            self::constrain($builder, $model->getTable(), $user);
        }
    }

    /**
     * Applies the visibility rule for one user, whoever is signed in.
     *
     * @param  Builder<covariant YakTask>  $builder
     */
    public static function constrain(Builder $builder, string $table, User $user): void
    {
        $repositories = app(RepositoryPeople::class);
        $userId = $user->id;

        $builder->where(fn (Builder $open) => $open
            ->where(function (Builder $threadless) use ($repositories, $table, $user): void {
                $threadless->whereNull("{$table}.thread_id");
                $repositories->scopeSlugColumn($threadless, "{$table}.repo", $user);
            })
            ->orWhereExists(function ($family) use ($repositories, $table, $user): void {
                $family->selectRaw('1')->from('threads as repository_task_thread')->whereColumn('repository_task_thread.id', "{$table}.thread_id");
                $repositories->scopeThreadFamilies($family, 'repository_task_thread', $user);
            }));

        $builder->whereNotExists(fn ($hidden) => $hidden
            ->selectRaw('1')
            ->from('threads as task_thread')
            ->join('threads as visibility_root', 'visibility_root.id', '=', DB::raw('coalesce(task_thread.root_thread_id, task_thread.id)'))
            ->whereColumn('task_thread.id', "{$table}.thread_id")
            ->where('visibility_root.visibility', ThreadVisibility::Private->value)
            ->where(fn ($owner) => $owner
                ->whereNull('visibility_root.owner_user_id')
                ->orWhere('visibility_root.owner_user_id', '!=', $userId))
            ->whereNotExists(fn ($shared) => $shared
                ->selectRaw('1')
                ->from('thread_shares')
                ->whereColumn('thread_shares.thread_id', 'visibility_root.id')
                ->where('thread_shares.user_id', $userId)));
    }
}
