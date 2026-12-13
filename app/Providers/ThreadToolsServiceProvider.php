<?php

namespace App\Providers;

use App\Services\Automations\AutomationToolRouter;
use App\Services\Connections\ConnectionToolRouter;
use App\Services\Plans\PlanToolRouter;
use App\Services\Threads\Lookup\ThreadLookupToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

/**
 * Adds the routers of plans, connections, thread lookup and automations. It is
 * listed before StackServiceProvider so that the stack router stays the outermost.
 */
class ThreadToolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([PlanToolRouter::class, ConnectionToolRouter::class, ThreadLookupToolRouter::class, AutomationToolRouter::class] as $router) {
            $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make($router, ['inner' => $inner]));
        }
    }
}
