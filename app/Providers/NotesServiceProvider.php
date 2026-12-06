<?php

namespace App\Providers;

use App\Services\Threads\Notes\NotesToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\ServiceProvider;

class NotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(YakToolRouter::class, fn (YakToolRouter $inner) => app()->make(NotesToolRouter::class, ['inner' => $inner]));
    }
}
