<?php

namespace App\Providers;

use App\Services\Linear\LinearToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

class LinearToolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make(LinearToolRouter::class, ['inner' => $inner]));
    }
}
