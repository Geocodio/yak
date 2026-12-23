<?php

namespace App\Models\Scopes;

use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides the repositories that a signed-in person cannot open on GitHub, administrators included. Jobs and commands, which
 * have no signed-in user, see everything. Code in a request that must know every repository, such as a check for a name
 * that is taken, opts out with withoutVisibilityScope() and must not show what it finds.
 *
 * @implements Scope<Repository>
 */
class VisibleRepositoryScope implements Scope
{
    /**
     * @param  Builder<covariant Repository>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();

        if ($user instanceof User) {
            app(RepositoryPeople::class)->scopeRepositories($builder, $user);
        }
    }
}
