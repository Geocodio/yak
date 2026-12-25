<?php

namespace App\Models\Scopes;

use App\Models\Repository;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A preview deployment is hidden when its task's thread is hidden, by the
 * same rules as the task itself, and when its repository is hidden, which
 * decides alone for a deployment without a task.
 */
class VisibleDeploymentScope extends VisibleTaskChildScope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        parent::apply($builder, $model);

        if (auth()->user() instanceof User) {
            $builder->whereExists(Repository::query()->selectRaw('1')->whereColumn('repositories.id', $model->getTable() . '.repository_id')->toBase());
        }
    }
}
