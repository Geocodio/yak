<?php

namespace App\Models\Scopes;

use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides the rows about a repository that a signed-in person cannot open on GitHub, for a model whose `repo` column holds
 * the slug. Rows without a repository stay visible. Jobs and commands see everything.
 *
 * @implements Scope<Model>
 */
class VisibleRepoColumnScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();

        if ($user instanceof User) {
            app(RepositoryPeople::class)->scopeSlugColumn($builder, $model->getTable() . '.repo', $user);
        }
    }
}
