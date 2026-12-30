<?php

use App\Providers\AppServiceProvider;
use App\Providers\ChannelServiceProvider;
use App\Providers\DecisionsServiceProvider;
use App\Providers\E2eServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HoldsServiceProvider;
use App\Providers\LinearToolServiceProvider;
use App\Providers\McpToolsServiceProvider;
use App\Providers\MultiRepoServiceProvider;
use App\Providers\NotesServiceProvider;
use App\Providers\ProjectToolServiceProvider;
use App\Providers\PublicRepoServiceProvider;
use App\Providers\PushServiceProvider;
use App\Providers\StackServiceProvider;
use App\Providers\ThreadSandboxServiceProvider;
use App\Providers\ThreadToolsServiceProvider;

return [
    AppServiceProvider::class,
    ChannelServiceProvider::class,
    DecisionsServiceProvider::class,
    E2eServiceProvider::class,
    FortifyServiceProvider::class,
    LinearToolServiceProvider::class,
    ProjectToolServiceProvider::class,
    MultiRepoServiceProvider::class,
    NotesServiceProvider::class,
    HoldsServiceProvider::class,
    PushServiceProvider::class,
    ThreadToolsServiceProvider::class,
    StackServiceProvider::class,
    ThreadSandboxServiceProvider::class,
    McpToolsServiceProvider::class,
    PublicRepoServiceProvider::class,
];
