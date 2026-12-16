<?php

namespace App\Providers;

use App\Services\Threads\McpToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

/**
 * Wraps the tool router just inside the public repo limits, which stay the outermost router.
 */
class McpToolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make(McpToolRouter::class, ['inner' => $inner]));
    }
}
