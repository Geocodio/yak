<?php

namespace App\Providers;

use App\Services\Threads\Decisions\DecisionsToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

class DecisionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make(DecisionsToolRouter::class, ['inner' => $inner]));
    }
}
