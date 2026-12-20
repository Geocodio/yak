<?php

namespace App\Providers;

use App\Services\Threads\Holds\HoldsToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

class HoldsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make(HoldsToolRouter::class, ['inner' => $inner]));
    }
}
