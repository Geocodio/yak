<?php

namespace App\Providers;

use App\Services\Automations\AutomationToolRouter;
use App\Services\Connections\ConnectionToolRouter;
use App\Services\Plans\PlanToolRouter;
use App\Services\Threads\Api\ApiRequestToolRouter;
use App\Services\Threads\Lookup\ThreadLookupToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

/**
 * Adds the routers of plans, connections, thread lookup, automations and API requests. It is
 * listed before StackServiceProvider so that the stack router wraps them; the router
 * of the public repo limits is wrapped last and is the outermost.
 */
class ThreadToolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([PlanToolRouter::class, ConnectionToolRouter::class, ThreadLookupToolRouter::class, AutomationToolRouter::class, ApiRequestToolRouter::class] as $router) {
            $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make($router, ['inner' => $inner]));
        }
    }
}
