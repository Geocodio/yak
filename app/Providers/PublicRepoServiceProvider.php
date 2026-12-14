<?php

namespace App\Providers;

use App\Services\Threads\PublicRepos\PublicRepoToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

/**
 * Wraps the tool router last, so that the router of the public repo limits is the outermost one.
 */
class PublicRepoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make(PublicRepoToolRouter::class, ['inner' => $inner]));
    }
}
