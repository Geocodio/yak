<?php

namespace App\Services\Threads\PublicRepos;

use App\Events\RepositoryBecamePublic;
use App\Services\Threads\Repos\RepositoryTemplateDrift;

/**
 * The template of a repo that became public was built with private access. It is destroyed and set up again in a
 * limited sandbox; threads wait for that setup. A setup that is already running is not started twice.
 */
class InvalidateTemplateOfPublicRepo
{
    public function __construct(private readonly RepositoryTemplateDrift $drift) {}

    public function handle(RepositoryBecamePublic $event): void
    {
        $this->drift->invalidateAndSetUp($event->repository, 'repo became public');
    }
}
