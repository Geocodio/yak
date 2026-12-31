<?php

namespace App\Providers;

use App\Services\Projects\ProjectToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

class ProjectToolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make(ProjectToolRouter::class, ['inner' => $inner]));
    }
}
